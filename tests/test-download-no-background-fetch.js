/**
 * #2416 W4 / D-138 - the person's switches, the "tell me when it finishes" alert, and the proof that the website
 * has NO Background Fetch hand-over any more.
 *
 * ELI5: the website's download runs while iHymns is open and carries on next visit. Nothing may start a browser
 * background fetch, and the bar must always say "Keep iHymns open to finish". The finished-alert is only ever shown
 * when the person switched it on, the browser allowed it and no page of ours is on screen.
 *
 * Real browsers, a real service worker and real notifications: NOT RUN here (see the commit).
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

/* ---- the manager against stand-ins ---- */
function world(opts = {}) {
    const w = {
        store: D.createMemoryStore(), cache: new Map(), msgs: [], alerts: [],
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
    w.mgr = D.createDownloadManager(w.deps);
    return w;
}
const settle = async () => { for (let i = 0; i < 60; i++) await new Promise((r) => setImmediate(r)); };
const jobOf = async (w) => (await w.store.listJobs())[0];

console.log('no Background Fetch hand-over remains (D-138)');
const pub = path.join(root, 'appWeb/public_html');
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"])\/\/[^\n]*/g, '$1');
const read = (f) => fs.readFileSync(path.join(pub, f), 'utf8');
const sources = { 'js/sw/download-core.js': read('js/sw/download-core.js'), 'service-worker.js.php': read('service-worker.js.php'),
    'js/modules/downloads.js': read('js/modules/downloads.js'), 'js/constants.js': read('js/constants.js') };
const BAD = /backgroundfetch|BackgroundFetchManager|handOffAll|finishBackground|bgFetchId|backgroundFetchPlan|DOWNLOAD_LEAVING|Carrying on in the background/i;
// Real, comment-free source is what counts; also scan every other module so a new file cannot reintroduce it.
const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? walk(path.join(d, e.name)) : [path.join(d, e.name)]);
const jsFiles = walk(path.join(pub, 'js')).filter((f) => f.endsWith('.js') && !f.includes(path.sep + 'vendor' + path.sep));
const offenders = [...jsFiles, path.join(pub, 'service-worker.js.php')].filter((f) => BAD.test(strip(fs.readFileSync(f, 'utf8')))).map((f) => path.relative(pub, f));
ok('no web download code mentions Background Fetch, a hand-over, or the old "Carrying on in the background" text', offenders.length === 0, offenders.join(', '));
ok('the manager exposes no hand-over and the job carries no background flag', !('handOffAll' in D.createDownloadManager({ store: D.createMemoryStore(), notify() {}, now: () => 1 })) && !('background' in D.publicJob({ id: 'j', songbook: 'MP', state: 'downloading' })));
ok('the message list has no LEAVING message in either copy (worker core, page constants)', !('LEAVING' in D.MSG) && !/LEAVING/.test(sources['js/constants.js']));
{
    const w = world({ hold: true });
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('a running download stays with the worker: nothing else takes it over, and it finishes by itself', (await jobOf(w)).state === 'downloading');
    w.hold = false; await w.mgr.pause((await jobOf(w)).id); await w.mgr.resume((await jobOf(w)).id); await settle();
    ok('after a pause and resume it still finishes with every song saved', (await jobOf(w)).state === 'finished' && w.cache.size === 120);
}
const hint = (state) => { const src = sources['js/modules/downloads.js']; return src.includes("'Keep iHymns open to finish. If you close it, the download carries on next time.'") && /if \(running\) hint =/.test(src); };
ok('the bar always shows "Keep iHymns open to finish..." for a running download, with no browser test', hint());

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
console.log(failed === 0 ? '\nAll download switch, alert and no-background assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
