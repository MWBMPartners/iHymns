/**
 * #2416 W1 — the download manager's rules (appWeb/public_html/js/sw/download-core.js).
 * Pure rules plus the manager run against stand-ins (no network, no browser stores).
 * Real service worker, IndexedDB and Cache Storage: NOT RUN here (needs real browsers).
 */
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
/* The file is a classic script (a service worker loads it with importScripts), so it is run the same way here:
   in a bare context where `self` is the global object, exactly as in a worker. */
const sandbox = { setImmediate, console, Promise, JSON, Math, Object, Array, Error };
sandbox.self = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(root, 'appWeb/public_html/js/sw/download-core.js'), 'utf8'), sandbox);
const D = sandbox.IHYMNS_DOWNLOADS;
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);

console.log('pure rules');
ok('only songs not saved at the current version are needed',
    eq(D.planNeeded([{ id: 'A', version: 1 }, { id: 'B', version: 2 }, { id: 'C', version: 3 }], { A: 1, B: 1 }), ['B', 'C']));
ok('a batch is at most 50', D.nextBatch(Array.from({ length: 120 }, (_, i) => 'S' + i)).length === 50 && D.BATCH_SIZE === 50);
const r1 = D.retryPlan(0, null), r3 = D.retryPlan(3, null);
ok('retry waits grow and the 4th failure gives up', r1.waitMs < D.retryPlan(1, null).waitMs && !r1.giveUp && !D.retryPlan(2, null).giveUp && r3.giveUp);
ok('Retry-After is honoured as a minimum', D.retryPlan(0, 30).waitMs >= 30000);
ok('a late reply (old generation) or other scope is refused', !D.acceptReply({ generation: 0, scope: 'a' }, 1, 'a') && !D.acceptReply({ generation: 0, scope: 'a' }, 0, 'b') && D.acceptReply({ generation: 0, scope: 'a' }, 0, 'a') && D.acceptReply({ generation: 0, scope: null }, 0, undefined));
ok('a saved copy is removed only for gone/unavailable under the same scope',
    D.mayRemoveSaved('gone', 'a', 'a') && D.mayRemoveSaved('unavailable', null, null) && !D.mayRemoveSaved('gone', 'a', 'b') && !D.mayRemoveSaved('moved', 'a', 'a') && !D.mayRemoveSaved('ok', 'a', 'a'));
ok('too little space waits; unknown space does not block', !D.enoughSpace(1000) && D.enoughSpace(null) && D.enoughSpace(D.MIN_FREE_BYTES));

/* ---- the manager against stand-ins ---- */
function world(opts = {}) {
    const w = {
        store: opts.store || D.createMemoryStore(), cache: opts.cache || new Map(), msgs: [], sleeps: [], calls: { manifest: 0, batch: [] },
        manifest: opts.manifest || Array.from({ length: opts.n || 120 }, (_, i) => ({ id: 'MP-' + String(i + 1).padStart(4, '0'), version: 1 })),
        scope: 'licensed', free: opts.free === undefined ? null : opts.free, onBatch: opts.onBatch || null, onManifest: opts.onManifest || null,
        gone: new Set(), clock: 1000
    };
    w.deps = {
        store: w.store,
        notify: (m) => w.msgs.push(m),
        now: () => (w.clock += 1),
        sleep: async (ms) => { w.sleeps.push(ms); },
        freeSpace: async () => w.free,
        saveSong: async (id, html) => { w.cache.set(id, html); },
        removeSong: async (id) => { w.cache.delete(id); },
        fetchManifest: async () => {
            w.calls.manifest++;
            if (w.onManifest) { const r = await w.onManifest(w.calls.manifest); if (r) return r; }
            return { status: 200, scope: w.scope, body: { songs: w.manifest } };
        },
        fetchBatch: async (book, ids) => {
            w.calls.batch.push(ids);
            if (w.onBatch) { const r = await w.onBatch(w.calls.batch.length, ids); if (r) return r; }
            return { status: 200, scope: w.scope, body: { results: ids.map((id) => {
                const m = w.manifest.find((x) => x.id === id);
                return w.gone.has(id) || !m ? { id, status: 'gone' } : { id, status: 'ok', version: m.version, html: '<p>' + id + '</p>' };
            }) } };
        }
    };
    w.mgr = D.createDownloadManager(w.deps);
    return w;
}
const settle = async (w) => { for (let i = 0; i < 60; i++) { await new Promise((r) => setImmediate(r)); } };
const jobOf = async (w) => (await w.store.listJobs())[0];

console.log('a normal download');
{
    const w = world();
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' });
    await settle(w);
    const j = await jobOf(w);
    ok('all songs saved, in batches of 50 (50, 50, 20)', w.cache.size === 120 && eq(w.calls.batch.map((b) => b.length), [50, 50, 20]));
    ok('the job finishes with the right count and its name', j.state === 'finished' && j.saved === 120 && j.name === 'Mission Praise');
    ok('progress messages name the songbook and report counts', w.msgs.some((m) => m.jobs && m.jobs[0] && m.jobs[0].songbook === 'MP' && m.jobs[0].done > 0 && m.jobs[0].done < 120));
    const again = await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('asking again for a finished book runs a fresh, empty job (nothing left to fetch)', w.calls.batch.length === 3);
}
console.log('start twice while running');
{
    const w = world({ onBatch: async (n) => { if (n === 1) { const a = await w.mgr.start({ songbook: 'MP', name: 'x' }); w.same = a.id; } return null; } });
    const first = await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('the same book twice shows the running job, not a second one', w.same === first.id && (await w.store.listJobs()).length === 1);
}
console.log('resume, pause');
{
    const w = world({ onBatch: async (n) => { if (n === 2) { await w.mgr.pause((await jobOf(w)).id); return { status: 200, scope: 'licensed', body: { results: [] } }; } return null; } });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    let j = await jobOf(w);
    ok('pause stops after the batch in flight is dropped; 50 saved, the rest kept in the queue', j.state === 'paused' && w.cache.size === 50 && j.queue.length === 70);
    const mgr2 = D.createDownloadManager(w.deps);          // "the browser stopped the worker": a new manager, same saved state
    await mgr2.resumeAll();
    await settle(w);
    ok('a paused job stays paused when everything resumes', (await jobOf(w)).state === 'paused' && w.cache.size === 50);
    w.onBatch = null;
    await mgr2.resume(j.id);
    await settle(w);
    j = await jobOf(w);
    ok('resume carries on from song 51, not from the start', j.state === 'finished' && w.cache.size === 120 && eq(w.calls.batch.slice(2).map((b) => b[0]), ['MP-0051', 'MP-0101']));
}
{
    const w = world({ onBatch: async (n) => { if (n === 2) throw new Error('worker killed'); return null; } });
    // a killed worker leaves the job "downloading": simulate by running one manager that dies, then a new one
    w.deps.fetchBatch = ((orig) => async (b, ids) => { if (w.calls.batch.length === 1) { w.calls.batch.push(ids); return { status: 0, scope: null, body: null, killed: true }; } return orig(b, ids); })(w.deps.fetchBatch);
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('a network failure is retried and the job still finishes', j.state === 'finished' && w.cache.size === 120);
}
console.log('failures');
{
    const w = world({ onBatch: async (n, ids) => (ids[0] === 'MP-0051' ? { status: 500, scope: 'licensed', body: null } : null) });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('a batch that keeps failing is tried 4 times, then marked failed, and the rest carries on',
        w.calls.batch.filter((b) => b[0] === 'MP-0051').length === 4 && j.failed === 50 && w.cache.size === 70 && j.state === 'finished-problems');
    ok('waits between tries grew', w.sleeps.length >= 3 && w.sleeps[1] > w.sleeps[0]);
}
{
    let throttled = 0;
    const w = world({ onBatch: async (n) => (n <= 6 ? (throttled++, { status: 429, scope: 'licensed', retryAfter: 30, body: null }) : null) });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('"slow down" (429) waits as long as the server says and is never counted as a failure', throttled === 6 && w.sleeps.every((s) => s >= 30000) && j.failed === 0 && j.state === 'finished');
}
console.log('space');
{
    const w = world({ free: 1024 });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('too little space: nothing is fetched and the job says it is waiting for space', (await jobOf(w)).state === 'waiting-space' && w.calls.batch.length === 0);
}
console.log('cancel keeps saved songs');
{
    const w = world({ onBatch: async (n) => { if (n === 2) { await w.mgr.cancel((await jobOf(w)).id); return { status: 200, scope: 'licensed', body: { results: [] } }; } return null; } });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('cancel stops the rest but the 50 saved songs stay (D-128 answer 2)', j.state === 'cancelled' && w.cache.size === 50 && j.saved === 50);
}
console.log('sign-out / change of reading rights');
{
    let cleared = null; const order = [];
    const w = world({ onBatch: async (n) => { if (n === 2) { await w.mgr.clearAll('signed-out', async () => { order.push('clear:gen=' + (await w.store.getGeneration())); w.cache.clear(); cleared = true; }); } return null; } });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('the generation was raised BEFORE the stored songs were cleared', order.length === 1 && order[0] === 'clear:gen=1');
    ok('a reply that arrives after the clear writes nothing; no job is left; no song is saved after the clear', w.cache.size === 0 && (await w.store.listJobs()).length === 0 && w.calls.batch.length === 2);
    ok('the page is told the downloads stopped', w.msgs.some((m) => m.stopped === 'signed-out'));
}
{
    const w = world({ onBatch: async (n) => { if (n === 2) { await w.store.setGeneration(5); } return null; } });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('a reply whose generation moved while it was in flight is thrown away (F2)', w.cache.size === 50 && (await w.store.listJobs()).length === 0);
}
{
    const w = world({ onBatch: async (n) => { if (n === 2) { w.scope = 'public-domain'; } return null; } });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('a reply for a different kind of reader stops the job and saves nothing from it', j.state === 'cancelled' && j.problem === 'reading-rights-changed' && w.cache.size === 50);
}
console.log('songs that change or disappear');
{
    const w = world({ onManifest: async (n) => (n === 2 ? { status: 200, scope: 'licensed', body: { songs: w.manifest.map((m) => (m.id === 'MP-0007' ? { ...m, version: 2 } : m)) } } : null) });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    const j = await jobOf(w);
    ok('a song changed during the download is fetched in one extra pass', eq(w.calls.batch.map((b) => b.length), [50, 50, 20, 1]) && w.calls.batch[3][0] === 'MP-0007');
}
{
    const saved = D.createMemoryStore();
    await saved.putSaved('MP', { 'MP-0001': 1, 'MP-0002': 1 });
    const cache = new Map([['MP-0001', 'old1'], ['MP-0002', 'old2']]);
    const w = world({ store: saved, cache, n: 3 });
    w.manifest = [{ id: 'MP-0001', version: 1 }, { id: 'MP-0002', version: 2 }, { id: 'MP-0003', version: 1 }];
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('only the songs that changed or are new are fetched', eq(w.calls.batch, [['MP-0002', 'MP-0003']]));
}
{
    const saved = D.createMemoryStore();
    await saved.putSaved('MP', { 'MP-0001': 1 });
    const cache = new Map([['MP-0001', 'old1']]);
    const w = world({ store: saved, cache, n: 2 });
    w.gone.add('MP-0001');
    w.manifest = [{ id: 'MP-0001', version: 2 }, { id: 'MP-0002', version: 1 }];   // listed but now answered "gone"
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('a song the server names gone (same scope) is removed from the device', !cache.has('MP-0001') && cache.has('MP-0002') && !('MP-0001' in await saved.getSaved('MP')));
}
{
    const saved = D.createMemoryStore();
    await saved.putSaved('MP', { 'MP-0001': 1 });
    const cache = new Map([['MP-0001', 'old1']]);
    const w = world({ store: saved, cache, n: 1, onBatch: async () => ({ status: 503, scope: null, body: null }) });
    w.manifest = [{ id: 'MP-0001', version: 2 }];
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('a server error never removes a saved copy', cache.has('MP-0001') && 'MP-0001' in await saved.getSaved('MP'));
}
{
    const w = world({ onManifest: async () => ({ status: 404, scope: 'licensed', body: null }) });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('an empty songbook finishes quietly without removing anything', (await jobOf(w)).state === 'finished' && w.calls.batch.length === 0);
}

console.log('following a service: nothing is kept, nothing is lost (#2613)');
{
    const room = { status: 200, scope: 'public-domain', keep: false, body: { songs: [], results: [] } };
    for (const [name, opts] of [
        ['the list', { onManifest: async () => room }],
        ['a batch', { onBatch: async () => ({ ...room, body: { results: [{ id: 'MP-0001', status: 'gone' }] } }) }],
        ['a refusal with a service answer', { onBatch: async () => ({ status: 403, scope: 'public-domain', keep: false, body: null }) }],
    ]) {
        const w = world(opts);
        w.cache.set('MP-0001', 'earlier copy');
        await w.mgr.start({ songbook: 'MP', name: 'x' });
        await settle(w);
        const j = await jobOf(w);
        ok(`${name}: the download pauses, says why, writes and removes nothing`,
            j.state === 'paused' && j.problem === 'following-service' && w.cache.size === 1 && w.cache.get('MP-0001') === 'earlier copy' && w.sleeps.length === 0,
            JSON.stringify([j.state, j.problem, w.cache.size]));
        w.onManifest = null; w.onBatch = null;
        await w.mgr.resume(j.id);
        await settle(w);
        ok(`${name}: resumed after the service it finishes`, (await jobOf(w)).state === 'finished' && w.cache.size === 120);
    }
    const w = world({ onManifest: async (n) => (n > 1 ? room : null) });
    await w.mgr.start({ songbook: 'MP', name: 'x' });
    await settle(w);
    ok('the last check answered while following counts as no answer', (await jobOf(w)).state === 'finished' && w.cache.size === 120);
}

console.log(failed === 0 ? '\nAll download-core assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
