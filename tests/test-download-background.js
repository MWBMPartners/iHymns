/**
 * #2416 W4 - leaving the page, the browser's Background Fetch, and the "tell me when it finishes" alert.
 *
 * ELI5: the worker must (1) hand the rest of a download to the browser when the person leaves, and still finish
 * the job itself when the browser cannot or will not; (2) throw away a late result after a sign-out; (3) only ever
 * show a "finished" alert when the person switched it on, the browser allowed it and no page of ours is on screen.
 *
 * Real browsers, a real service worker, real Background Fetch and real notifications: NOT RUN here (see the commit).
 */
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const sandbox = { setImmediate, console, Promise, JSON, Math, Object, Array, Error, URL, AbortController };
sandbox.self = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(root, 'appWeb/public_html/js/sw/download-core.js'), 'utf8'), sandbox);
const D = sandbox.IHYMNS_DOWNLOADS;
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);

console.log('the person\'s switches');
ok('both switches are OFF unless the value is exactly true', eq(D.normaliseSettings(null), { finishAlert: false, progressPush: false, mobileData: 'words-any' })
    && !D.normaliseSettings({ finishAlert: 'true', progressPush: 1 }).finishAlert && !D.normaliseSettings({ finishAlert: 'true', progressPush: 1 }).progressPush
    && D.normaliseSettings({ finishAlert: true, progressPush: true, mobileData: 'all' }).finishAlert === true);
ok('an unknown mobile-data word becomes the safe default', D.normaliseSettings({ mobileData: 'rubbish' }).mobileData === 'words-any');

console.log('the finish alert (pure rules)');
const on = D.normaliseSettings({ finishAlert: true });
const done = { id: 'j1', name: 'Mission Praise', songbook: 'MP', state: 'finished', saved: 120, failed: 0 };
const hidden = { permission: 'granted', pageVisible: false };
ok('shown when on, allowed, and no page is on screen', !!D.finishAlertPlan(done, on, hidden));
ok('not shown when the switch is off (the default)', D.finishAlertPlan(done, D.normaliseSettings({}), hidden) === null);
ok('not shown without the browser\'s permission (default, denied)', D.finishAlertPlan(done, on, { permission: 'default', pageVisible: false }) === null && D.finishAlertPlan(done, on, { permission: 'denied', pageVisible: false }) === null);
ok('not shown while a page of ours is on screen', D.finishAlertPlan(done, on, { permission: 'granted', pageVisible: true }) === null);
ok('not shown for a cancel or a pause', D.finishAlertPlan({ ...done, state: 'cancelled' }, on, hidden) === null && D.finishAlertPlan({ ...done, state: 'paused' }, on, hidden) === null);
const bad = D.finishAlertPlan({ ...done, state: 'finished-problems', saved: 117, failed: 3 }, on, hidden);
ok('a download with problems says so, with counts', bad && /with problems/.test(bad.title) && /117/.test(bad.body) && /3/.test(bad.body));
ok('the words name the songbook and never a song title or an address with a name in it', done && /Mission Praise/.test(D.finishAlertPlan(done, on, hidden).title) && D.finishAlertPlan(done, on, hidden).url === '/settings#settings-offline');

console.log('Background Fetch names and plans');
ok('a name round-trips, and a foreign name is refused', eq(D.parseBackgroundId(D.backgroundId('j123-4', 7)), { jobId: 'j123-4', generation: 7 }) && D.parseBackgroundId('something-else') === null && D.parseBackgroundId('ihymns-dl-x') === null);
const job = { id: 'j1', songbook: 'MP', state: 'downloading', queue: Array.from({ length: 120 }, (_, i) => 'MP-' + String(i + 1).padStart(4, '0')) };
const plan = D.backgroundFetchPlan(job, 3);
ok('120 songs become three requests (50, 50, 20) of words only', plan && plan.urls.length === 3 && plan.count === 120 && plan.urls.every((u) => u.includes('action=offline_songs') && u.includes('as=html') && !/audio|media/.test(u)));
ok('the ids can be read back from each address, in order', eq(plan.urls.flatMap((u) => D.idsFromBatchUrl(u)), job.queue));
ok('nothing is planned for an empty queue, a paused job or a missing queue', D.backgroundFetchPlan({ ...job, queue: [] }, 0) === null && D.backgroundFetchPlan({ ...job, state: 'paused' }, 0) === null && D.backgroundFetchPlan({ ...job, queue: null }, 0) === null);

/* ---- the manager against stand-ins ---- */
function world(opts = {}) {
    const w = {
        store: D.createMemoryStore(), cache: new Map(), msgs: [], alerts: [], bg: { started: [], aborted: [], live: new Set() },
        manifest: Array.from({ length: opts.n || 120 }, (_, i) => ({ id: 'MP-' + String(i + 1).padStart(4, '0'), version: 1 })),
        scope: 'licensed', clock: 1000, hold: !!opts.hold, ctx: { permission: 'granted', pageVisible: false }
    };
    const answer = (ids) => ({ status: 200, scope: w.scope, body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: '<p>' + id + '</p>' })) } });
    w.answer = answer;
    w.deps = {
        store: w.store, notify: (m) => w.msgs.push(m), now: () => (w.clock += 1), sleep: async () => {}, freeSpace: async () => null,
        saveSong: async (id, html) => { w.cache.set(id, html); }, removeSong: async (id) => { w.cache.delete(id); },
        fetchManifest: async () => ({ status: 200, scope: w.scope, body: { songs: w.manifest } }),
        fetchBatch: async (book, ids, signal) => {
            if (w.hold) return new Promise((res) => { signal && signal.addEventListener('abort', () => res({ status: 0 })); });
            return answer(ids);
        },
        alertContext: async () => w.ctx,
        showAlert: async (p) => { w.alerts.push(p); }
    };
    if (opts.bg !== false) {
        w.deps.backgroundFetch = {
            supported: () => opts.bg !== 'unsupported',
            start: async (id, urls, total, title) => { if (opts.bg === 'throws') throw new Error('no'); if (opts.bg === 'refuses') return false; w.bg.started.push({ id, urls, total, title }); w.bg.live.add(id); return true; },
            exists: async (id) => w.bg.live.has(id),
            abort: async (id) => { w.bg.aborted.push(id); w.bg.live.delete(id); }
        };
    }
    w.mgr = D.createDownloadManager(w.deps);
    return w;
}
const settle = async () => { for (let i = 0; i < 60; i++) await new Promise((r) => setImmediate(r)); };
const jobOf = async (w) => (await w.store.listJobs())[0];
/* Start a job whose first batch hangs, so it is "running" when the person leaves. */
async function runningJob(opts) { const w = world({ ...opts, hold: true }); await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle(); return w; }
const batchesFor = (w, which = 'all') => (w.bg.started[0] ? w.bg.started[0].urls : []).map((u) => ({ ids: D.idsFromBatchUrl(u), res: w.answer(D.idsFromBatchUrl(u)) })).filter((b, i) => which === 'all' || i < which);

console.log('leaving the page hands the rest to the browser');
{
    const w = await runningJob();
    ok('before leaving: a running job, nothing saved yet, no browser fetch', (await jobOf(w)).state === 'downloading' && w.cache.size === 0 && w.bg.started.length === 0);
    const handed = await w.mgr.handOffAll();
    const j = await jobOf(w);
    ok('one named fetch is started for the one job, with every song still needed', handed.length === 1 && w.bg.started.length === 1 && w.bg.started[0].urls.length === 3 && w.bg.started[0].title === 'Mission Praise');
    ok('the job is marked as carrying on in the background, and the page can see that', !!j.bgFetchId && (await w.mgr.list())[0].background === true);
    w.hold = false;
    await w.mgr.resumeAll(); await settle();
    ok('the worker does not fetch the same songs while the browser has them', w.cache.size === 0 && (await jobOf(w)).state === 'downloading');
    await w.mgr.finishBackground(j.bgFetchId, 'success', batchesFor(w));
    await settle();
    const end = await jobOf(w);
    ok('when the browser finishes, everything is saved and the job finishes', w.cache.size === 120 && end.state === 'finished' && end.saved === 120 && !end.bgFetchId);
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    w.hold = false;
    await w.mgr.finishBackground(id, 'fail', batchesFor(w, 1));
    await settle();
    const end = await jobOf(w);
    ok('a fetch that ends early keeps what arrived and the worker finishes the rest', end.state === 'finished' && w.cache.size === 120 && !end.bgFetchId);
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    await w.mgr.finishBackground(id, 'abort', batchesFor(w, 1));
    await settle();
    const j = await jobOf(w);
    ok('stopping it in the browser\'s own notice PAUSES the job (does not delete it), keeping what arrived', j.state === 'paused' && w.cache.size === 50 && !j.bgFetchId);
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    const batches = batchesFor(w);
    w.hold = false;
    await w.mgr.clearAll('sign-out', async () => { w.cache.clear(); });
    await w.mgr.finishBackground(id, 'success', batches);
    await settle();
    ok('a result that arrives after a sign-out is thrown away: nothing saved, no job comes back', w.cache.size === 0 && (await w.store.listJobs()).length === 0);
    ok('the sign-out also stopped the browser\'s fetch', w.bg.aborted.includes(id));
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    await w.store.setGeneration(1);      /* a sign-out happened elsewhere; the old job row is still lying around */
    await w.mgr.finishBackground(id, 'success', batchesFor(w));
    await settle();
    ok('a result from before the generation moved is ignored outright: nothing saved, the old row untouched', w.cache.size === 0 && (await jobOf(w))?.bgFetchId === id);
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    const batches = batchesFor(w).map((b) => ({ ...b, res: { ...b.res, scope: 'other-reader' } }));
    w.hold = false;
    await w.mgr.finishBackground(id, 'success', batches);
    await settle();
    ok('a result made for a different kind of reader is not saved', w.cache.size === 0 && (await jobOf(w)).state === 'cancelled');
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const j = await jobOf(w);
    await w.mgr.pause(j.id);
    ok('pausing stops the browser\'s fetch too', w.bg.aborted.includes(j.bgFetchId) && (await jobOf(w)).state === 'paused');
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const j = await jobOf(w);
    await w.mgr.cancel(j.id);
    ok('cancelling stops the browser\'s fetch and keeps the songs already saved', w.bg.aborted.includes(j.bgFetchId) && (await jobOf(w)).state === 'cancelled');
}
{
    const w = await runningJob();
    await w.mgr.handOffAll();
    const id = (await jobOf(w)).bgFetchId;
    w.bg.live.delete(id);          /* the browser lost it */
    w.hold = false;
    await w.mgr.resumeAll(); await settle();
    const j = await jobOf(w);
    ok('a fetch the browser no longer has never leaves the job waiting for ever', j.state === 'finished' && w.cache.size === 120 && !j.bgFetchId);
}
{
    const w = await runningJob();
    await w.mgr.finishBackground('ihymns-dl-nonexistent-g0', 'success', []);
    await w.mgr.finishBackground('not-ours', 'success', []);
    ok('a result for an unknown or foreign name is ignored', (await jobOf(w)).state === 'downloading');
}

console.log('never blocking: where the browser cannot, or will not');
for (const mode of ['unsupported', 'refuses', 'throws', false]) {
    const w = await runningJob({ bg: mode });
    const handed = await w.mgr.handOffAll();
    w.hold = false;
    await w.mgr.pause((await jobOf(w)).id); await w.mgr.resume((await jobOf(w)).id); await settle();
    const j = await jobOf(w);
    ok(`${mode === false ? 'no Background Fetch at all' : 'Background Fetch ' + mode}: nothing is handed over and the worker finishes the job itself`, handed.length === 0 && !j.bgFetchId && j.state === 'finished' && w.cache.size === 120);
}

console.log('the finish alert, end to end');
async function finishWith(settings, ctx, how) {
    const w = world();
    if (ctx) w.ctx = ctx;
    await w.mgr.setSettings(settings);
    const j = await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' });
    if (how === 'cancel') { await w.mgr.cancel(j.id); }
    await settle();
    return w;
}
ok('switch off (the default): no alert, ever', (await finishWith({}, null)).alerts.length === 0);
ok('switch on, allowed, nobody looking: exactly one alert for the finished job', (await finishWith({ finishAlert: true }, null)).alerts.length === 1);
ok('switch on but a page is on screen: no alert', (await finishWith({ finishAlert: true }, { permission: 'granted', pageVisible: true })).alerts.length === 0);
ok('switch on but permission not given: no alert', (await finishWith({ finishAlert: true }, { permission: 'default', pageVisible: false })).alerts.length === 0);
{
    const w = world({ hold: true });
    await w.mgr.setSettings({ finishAlert: true });
    const j = await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    await w.mgr.cancel(j.id); await settle();
    ok('a cancelled download never alerts', w.alerts.length === 0);
}
{
    const w = world();
    w.deps.showAlert = async () => { throw new Error('boom'); };
    w.mgr = D.createDownloadManager(w.deps);
    await w.mgr.setSettings({ finishAlert: true });
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('a failing alert never spoils a finished download', (await jobOf(w)).state === 'finished' && w.cache.size === 120);
}
{
    const w = world();
    await w.mgr.setSettings({ finishAlert: true, progressPush: true });
    await w.mgr.clearAll('sign-out', async () => {});
    ok('a sign-out clear leaves the person\'s switches alone (they are preferences, not saved songs)', (await w.mgr.getSettings()).finishAlert === true);
}
console.log(failed === 0 ? '\nAll download background assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
