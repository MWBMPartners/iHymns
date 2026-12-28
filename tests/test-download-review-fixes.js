/**
 * #2416 review fixes (Opus review of 39d78c24 and 556d938c) — the worker's own path only.
 *
 * Covers: Remove / Clear cache leaving the manager's "saved" list behind (S2), the "Wi-Fi only" choice (3),
 * finishing under the lock (6), the page listening on `document` (10), the second device needing permission (11),
 * Reset All Settings (12), the Lock Screen wording matching the privacy page (15), and the worker glue (16).
 * Real browsers, real caches and a real phone connection: NOT RUN here.
 */
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const sandbox = { setImmediate, console, Promise, JSON, Math, Object, Array, Error };
sandbox.self = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8'), sandbox);
const D = sandbox.IHYMNS_DOWNLOADS;
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const settle = async () => { for (let i = 0; i < 80; i++) await new Promise((r) => setImmediate(r)); };

function world(opts = {}) {
    const w = {
        store: D.createMemoryStore(), cache: new Map(), msgs: [], alerts: [], conn: opts.conn || null, onBatch: opts.onBatch || null,
        onLastManifest: opts.onLastManifest || null, manifestCalls: 0,
        manifest: Array.from({ length: opts.n || 120 }, (_, i) => ({ id: 'MP-' + String(i + 1).padStart(4, '0'), version: 1 })), clock: 1000, batches: 0,
    };
    w.deps = {
        store: w.store, notify: (m) => w.msgs.push(m), now: () => (w.clock += 1), sleep: async () => {}, freeSpace: async () => null,
        saveSong: async (id, html) => { w.cache.set(id, html); }, removeSong: async (id) => { w.cache.delete(id); },
        connection: () => w.conn,
        alertContext: async () => ({ permission: 'granted', pageVisible: false }), showAlert: async (p) => { w.alerts.push(p); },
        fetchManifest: async () => {
            w.manifestCalls++;
            if (w.onLastManifest) await w.onLastManifest(w.manifestCalls);
            return { status: 200, scope: 's', body: { songs: w.manifest } };
        },
        fetchBatch: async (book, ids) => {
            w.batches++;
            if (w.onBatch) await w.onBatch(w.batches);
            return { status: 200, scope: 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: '<p>' + id + '</p>' })) } };
        },
    };
    if (opts.verify) w.deps.listSavedIds = async () => new Set(w.cache.keys());
    w.mgr = D.createDownloadManager(w.deps);
    w.job = async () => (await w.store.listJobs())[0];
    w.evictBook = (book) => w.mgr.evictSongbook(book, async () => { for (const k of [...w.cache.keys()]) w.cache.delete(k); });
    return w;
}

console.log('S2: Remove empties the manager\'s saved list too');
{
    const w = world();
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('first save stores every song', w.cache.size === 120);
    await w.evictBook('MP'); await settle();
    ok('Remove empties the songs and the saved list and the job rows for that book', w.cache.size === 0 && Object.keys(await w.store.getSaved('MP')).length === 0 && (await w.store.listJobs()).length === 0);
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('saving the book again after Remove stores the songs (not 0)', w.cache.size === 120 && (await w.job()).state === 'finished');
}
{
    const w = world({ onBatch: async (n) => { if (n === 2) await w.mgr.cancel((await w.job()).id); } });
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('Cancel keeps the songs already saved', (await w.job()).state === 'cancelled' && w.cache.size === 50);
    await w.evictBook('MP'); await settle();
    w.onBatch = null;
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('Cancel, then Remove, then Save stores every song', w.cache.size === 120 && (await w.job()).state === 'finished');
}
{
    let w; w = world({ onBatch: async (n) => { if (n === 1) { await w.evictBook('MP'); } } });
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    ok('Remove while a download runs ends the job and leaves nothing saved behind', (await w.store.listJobs()).length === 0 && w.cache.size === 0 && Object.keys(await w.store.getSaved('MP')).length === 0);
}
{
    const w = world();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    await w.mgr.start({ songbook: 'OTHER', name: 'y' }); await settle();
    const before = Object.keys(await w.store.getSaved('OTHER')).length;
    await w.evictBook('MP');
    ok('Removing one book leaves another book\'s saved list alone', Object.keys(await w.store.getSaved('OTHER')).length === before);
}
console.log('S2: the saved list is checked against the real cache when a job starts');
{
    const w = world({ verify: true });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    w.cache.clear();                                  // something emptied the songs without telling the manager
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('songs missing from the real cache are fetched again', w.cache.size === 120 && (await w.job()).state === 'finished');
}
{
    const w = world({ verify: true });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    const calls = w.batches;
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('songs that really are cached are not fetched again', w.batches === calls);
}
console.log('S2: Clear cache goes through the worker');
{
    const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
    ok('the worker has a clear-everything message that goes through the manager', /'CLEAR_ALL_CACHES'[\s\S]{0,900}mgr\.clearAll\(/.test(sw));
    const st = strip(fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
    const m = /clearCacheBtn\.addEventListener\('click'[\s\S]*?\n {12}\}\);/.exec(st);
    ok('the Clear cache button asks the worker and does not delete caches by itself first', !!m && /CLEAR_ALL_CACHES/.test(m[0]) && !/caches\.keys\(\)[\s\S]*navigator\.serviceWorker/.test(m[0].split('CLEAR_ALL_CACHES')[0]));
    ok('Remove (EVICT_SONGBOOK) goes through the manager in the worker', /EVICT_SONGBOOK'[\s\S]{0,1500}evictSongbook\(/.test(sw));
}

console.log('3: "Wi-Fi only"');
ok('the rule: only "Wi-Fi only" on a mobile or data-saving connection stops a download', (() => {
    const c = D.connectionAllows;
    return typeof c === 'function' && c({ mobileData: 'wifi-only' }, { type: 'cellular' }) === false && c({ mobileData: 'wifi-only' }, { saveData: true }) === false
        && c({ mobileData: 'wifi-only' }, { type: 'wifi' }) === true && c({ mobileData: 'wifi-only' }, null) === true && c({ mobileData: 'wifi-only' }, undefined) === true
        && c({ mobileData: 'words-any' }, { type: 'cellular' }) === true && c({ mobileData: 'all' }, { type: 'cellular' }) === true && c({}, { type: 'cellular' }) === true;
})());
{
    const w = world({ conn: { type: 'cellular' } });
    await w.mgr.setSettings({ mobileData: 'wifi-only' });
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    let j = await w.job();
    ok('on mobile data with "Wi-Fi only": nothing is fetched and the job waits with a plain reason', w.batches === 0 && w.cache.size === 0 && j.state === 'waiting-connection' && j.problem === 'wifi-only');
    w.conn = { type: 'wifi' };
    await w.mgr.resumeAll(); await settle();
    ok('back on Wi-Fi it carries on by itself and finishes', (await w.job()).state === 'finished' && w.cache.size === 120);
}
{
    let w; w = world({ conn: { type: 'wifi' }, onBatch: async (n) => { if (n === 1) w.conn = { type: 'cellular' }; } });
    await w.mgr.setSettings({ mobileData: 'wifi-only' });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    const j = await w.job();
    ok('the connection is checked before EACH batch: changing to mobile data mid-way pauses at the next one', w.batches === 1 && j.state === 'waiting-connection' && j.problem === 'wifi-only');
}
{
    const w = world({ conn: { type: 'cellular' } });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('by default (any connection) mobile data is used for words', (await w.job()).state === 'finished');
}
{
    const w = world({ conn: { type: 'cellular' } });
    await w.mgr.setSettings({ mobileData: 'all' });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('"all" also downloads on mobile data', (await w.job()).state === 'finished');
}
{
    const M = await import(path.join(pub, 'js/modules/downloads.js'));
    const d = M.describeJob({ id: 'j', songbook: 'MP', name: 'Mission Praise', state: 'waiting-connection', total: 10, done: 3, failed: 0, problem: 'wifi-only' });
    ok('the bar says plainly that it waits for Wi-Fi', /Wi-?Fi/.test(d.text) && d.canCancel);
    const st = strip(fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
    const m = /mobileDataSelect\.addEventListener\('change'[\s\S]*?\n {12}\}\);/.exec(st);
    ok('changing the mobile-data drop-down tells the worker', !!m && /sendDownloadSettings\(/.test(m[0]));
    const dl = strip(fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8'));
    ok('a change of connection on the page nudges the worker to re-check', /connection[\s\S]{0,200}addEventListener\('change'[\s\S]{0,200}DOWNLOAD_MSG\.STATUS/.test(dl));
    const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
    ok('the worker reads the connection from the browser and carries on after a settings change', /connection:\s*\(\)\s*=>[\s\S]{0,120}navigator\.connection/.test(sw) && /DOWNLOAD_SETTINGS[\s\S]{0,400}resumeAll/.test(sw));
}

console.log('6: finishing re-reads the job under the lock');
{
    let w; w = world({ onLastManifest: async (n) => { if (n === 2) await w.mgr.cancel((await w.job()).id); } });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    const j = await w.job();
    ok('a cancel during the last check ends as cancelled: no "finished", no alert', j.state === 'cancelled' && w.alerts.length === 0);
}
{
    let w; w = world({ onLastManifest: async (n) => { if (n === 2) await w.mgr.clearAll('signed-out', async () => {}); } });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('a sign-out during the last check leaves no job row and no alert', (await w.store.listJobs()).length === 0 && w.alerts.length === 0);
}
{
    let w; w = world({ onLastManifest: async (n) => { if (n === 2) await w.store.setGeneration((await w.store.getGeneration()) + 1); } });
    await w.mgr.setSettings({ finishAlert: true });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('a change of reading rights during the last check is never turned into "finished" or an alert', (await w.store.listJobs()).every((j) => j.state !== 'finished') && w.alerts.length === 0);
}
{
    const w = world();
    await w.mgr.setSettings({ finishAlert: true });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('a normal finish still finishes and still alerts when asked', (await w.job()).state === 'finished' && w.alerts.length === 1);
}

console.log('10: the page listens on document');
{
    const dl = strip(fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8'));
    ok('downloads.js listens for EVT_PROFILE_APPLIED on document (profile-sync dispatches it there)', /document\.addEventListener\(EVT_PROFILE_APPLIED/.test(dl) && !/window\.addEventListener\(EVT_PROFILE_APPLIED/.test(dl));
    const ps = strip(fs.readFileSync(path.join(pub, 'js/modules/profile-sync.js'), 'utf8'));
    ok('profile-sync dispatches it on document', /document\.dispatchEvent\(new CustomEvent\(EVT_PROFILE_APPLIED/.test(ps));
    const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/' });
    const posted = [];
    Object.defineProperty(dom.window.navigator, 'serviceWorker', { value: { controller: { postMessage: (m) => posted.push(m) }, addEventListener() {}, ready: Promise.resolve({ active: { postMessage: (m) => posted.push(m) } }) } });
    const keep = {}; for (const k of ['window', 'document', 'navigator', 'localStorage', 'CustomEvent']) keep[k] = Object.getOwnPropertyDescriptor(globalThis, k);
    Object.defineProperty(globalThis, 'window', { value: dom.window, configurable: true });
    Object.defineProperty(globalThis, 'document', { value: dom.window.document, configurable: true });
    Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
    Object.defineProperty(globalThis, 'localStorage', { value: dom.window.localStorage, configurable: true });
    const Fresh = await import(path.join(pub, 'js/modules/downloads.js') + '?fresh=' + Date.now());
    await settle();
    const before = posted.filter((m) => m.type === 'DOWNLOAD_SETTINGS').length;
    dom.window.document.dispatchEvent(new dom.window.CustomEvent('ihymns:profile-applied', { detail: { keys: [] } }));
    await settle();
    ok('an applied account setting is passed to the worker', posted.filter((m) => m.type === 'DOWNLOAD_SETTINGS').length === before + 1 && typeof Fresh.bootDownloads === 'function');
    for (const k of Object.keys(keep)) { if (keep[k]) Object.defineProperty(globalThis, k, keep[k]); else delete globalThis[k]; }
}

console.log('11: a second device without permission');
{
    const M = await import(path.join(pub, 'js/modules/offline-alerts.js'));
    const C = await import(path.join(pub, 'js/constants.js'));
    const mem = (init = {}) => { const m = { ...init }; return { getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, removeItem: (k) => { delete m[k]; } }; };
    for (const permission of ['default', 'denied']) {
        const dom = new JSDOM('<!doctype html><body><input type="checkbox" id="setting-offline-finish-alert"><div id="setting-offline-finish-alert-note"></div></body>');
        const doc = dom.window.document;
        M.wireOfflineSwitches(doc, { storage: mem({ [C.STORAGE_OFFLINE_FINISH_ALERT]: 'true' }), notification: { permission, requestPermission: async () => 'granted' }, syncStorage() {}, tellWorker() {} });
        ok(`stored on but permission is "${permission}": shown off, with "needs permission on this device"`, !doc.getElementById('setting-offline-finish-alert').checked && /needs permission on this device/i.test(doc.getElementById('setting-offline-finish-alert-note').textContent));
    }
    const dom = new JSDOM('<!doctype html><body><input type="checkbox" id="setting-offline-finish-alert"><div id="setting-offline-finish-alert-note"></div></body>');
    M.wireOfflineSwitches(dom.window.document, { storage: mem({ [C.STORAGE_OFFLINE_FINISH_ALERT]: 'true' }), notification: { permission: 'granted', requestPermission: async () => 'granted' }, syncStorage() {}, tellWorker() {} });
    ok('stored on and permission granted: shown on, no warning', dom.window.document.getElementById('setting-offline-finish-alert').checked && dom.window.document.getElementById('setting-offline-finish-alert-note').textContent === '');
}

console.log('12: Reset All Settings');
{
    const st = strip(fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
    const m = /resetBtn\.addEventListener\('click'[\s\S]*?this\.app\.router\.navigate\('\/settings'\);/.exec(st);
    ok('reset removes the two switches and the mobile-data choice', !!m && ['STORAGE_OFFLINE_FINISH_ALERT', 'STORAGE_OFFLINE_PROGRESS_PUSH', 'STORAGE_OFFLINE_MOBILE_DATA'].every((k) => new RegExp('removeItem\\(' + k + '\\)').test(m[0])));
    ok('reset tells the account sync about both switches and tells the worker', !!m && /syncStorage\(STORAGE_OFFLINE_FINISH_ALERT\)/.test(m[0]) && /syncStorage\(STORAGE_OFFLINE_PROGRESS_PUSH\)/.test(m[0]) && /sendDownloadSettings\(/.test(m[0]));
}

console.log('15: the Lock Screen words match the privacy page');
{
    const settingsPhp = fs.readFileSync(path.join(pub, 'includes/pages/settings.php'), 'utf8');
    const block = /id="setting-offline-progress-push-help">([\s\S]*?)<\/small>/.exec(settingsPhp);
    const text = block ? block[1].replace(/\s+/g, ' ').toLowerCase() : '';
    ok('Settings says nothing is sent yet and never song titles', /nothing is sent to us|no download details are sent/.test(text) && /never song titles/.test(text) && !/tells our server which songbook is downloading, and how far/.test(text));
    ok('Settings says the app will tell the server only once the apps do this', /until the apps do this/.test(text) || /when the app (starts to|does)/.test(text));
}

console.log('16: worker glue (the file is read; real browsers NOT RUN)');
{
    const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
    ok('both fetches read the content-scope header from the reply', (sw.match(/hdrScope\(resp\)/g) || []).length >= 2 && /X-iHymns-Content-Scope/.test(sw.slice(sw.indexOf('const hdrScope'), sw.indexOf('const hdrScope') + 120)));
    ok('the alert context asks every window whether it is visible', /alertContext:[\s\S]{0,600}visibilityState === 'visible'/.test(sw));
    ok('the settings message reaches the manager', /'DOWNLOAD_SETTINGS'[\s\S]{0,300}mgr\.setSettings\(/.test(sw));
    ok('the finished notice is shown through showNotification with the plan\'s own words', /showAlert:[\s\S]{0,300}showNotification\(plan\.title/.test(sw));
}
console.log(failed === 0 ? '\nAll review-fix assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
