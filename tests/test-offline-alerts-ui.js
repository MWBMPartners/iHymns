/**
 * #2416 W4 - the two download switches on the Settings page (js/modules/offline-alerts.js) and where they are wired.
 *
 * ELI5: both switches start OFF; the browser's permission question is asked only when the person turns "Tell me when a
 * download finishes" ON (never at the first download, never at page load); a "no" leaves it OFF and says why in plain
 * words; the Lock Screen card switch only stores a choice. Every change is told to the account sync and to the worker.
 *
 * Real browser permission prompts, real notifications and a real service worker: NOT RUN here.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const M = await import(path.join(pub, 'js/modules/offline-alerts.js'));
const C = await import(path.join(pub, 'js/constants.js'));
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const memStore = (init = {}) => { const m = { ...init }; return { getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, removeItem: (k) => { delete m[k]; }, _m: m }; };

console.log('reading the switches');
ok('both are OFF with nothing stored, with junk, and with blocked storage', (() => {
    const s = M.readOfflineSwitches(memStore());
    const j = M.readOfflineSwitches(memStore({ [C.STORAGE_OFFLINE_FINISH_ALERT]: '1', [C.STORAGE_OFFLINE_PROGRESS_PUSH]: 'yes' }));
    const b = M.readOfflineSwitches({ getItem() { throw new Error('blocked'); } });
    return !s.finishAlert && !s.progressPush && !j.finishAlert && !j.progressPush && !b.finishAlert && !b.progressPush;
})());
ok('only the text "true" turns one on', M.readOfflineSwitches(memStore({ [C.STORAGE_OFFLINE_FINISH_ALERT]: 'true' })).finishAlert === true);
ok('off removes the key (the registry default) and on stores "true"', (() => { const s = memStore(); M.writeSwitch(C.STORAGE_OFFLINE_FINISH_ALERT, true, s); const a = s._m[C.STORAGE_OFFLINE_FINISH_ALERT]; M.writeSwitch(C.STORAGE_OFFLINE_FINISH_ALERT, false, s); return a === 'true' && !(C.STORAGE_OFFLINE_FINISH_ALERT in s._m); })());

console.log('asking permission');
const note = (permission, answer) => { const n = { permission, calls: 0, requestPermission: async () => { n.calls++; return answer; } }; return n; };
ok('a browser with no notifications cannot turn it on, and is never asked', (await M.askToTurnFinishAlertOn(undefined)).reason === 'unsupported' && (await M.askToTurnFinishAlertOn({})).on === false);
{ const n = note('granted', 'granted'); const r = await M.askToTurnFinishAlertOn(n); ok('already allowed: on, with no new question', r.on && n.calls === 0); }
{ const n = note('denied', 'granted'); const r = await M.askToTurnFinishAlertOn(n); ok('blocked in the browser: stays off, and the question is not asked again', !r.on && r.reason === 'denied' && n.calls === 0); }
{ const n = note('default', 'granted'); const r = await M.askToTurnFinishAlertOn(n); ok('asked once and allowed: on', r.on && n.calls === 1); }
{ const n = note('default', 'denied'); const r = await M.askToTurnFinishAlertOn(n); ok('asked and refused: off, "denied"', !r.on && r.reason === 'denied'); }
{ const n = note('default', 'default'); const r = await M.askToTurnFinishAlertOn(n); ok('question closed without an answer: off, "dismissed"', !r.on && r.reason === 'dismissed'); }
{ const n = { permission: 'default', requestPermission: async () => { throw new Error('x'); } }; const r = await M.askToTurnFinishAlertOn(n); ok('a browser error leaves it off', !r.on); }
ok('every refusal is explained in plain words', ['unsupported', 'denied', 'dismissed'].every((x) => M.finishAlertRefusal(x).length > 20 && !/\b(API|permission denied|null)\b/.test(M.finishAlertRefusal(x))));

console.log('the Settings controls');
const html = `<input type="checkbox" id="setting-offline-finish-alert"><div id="setting-offline-finish-alert-note"></div><input type="checkbox" id="setting-offline-progress-push">`;
async function page(init, notification) {
    const dom = new JSDOM(`<!doctype html><body>${html}</body>`);
    const doc = dom.window.document, storage = memStore(init), told = [], worker = [];
    M.wireOfflineSwitches(doc, { storage, notification, syncStorage: (k) => told.push(k), tellWorker: () => worker.push(1) });
    const tick = () => new Promise((r) => setTimeout(r, 5));
    return { doc, storage, told, worker, a: doc.getElementById('setting-offline-finish-alert'), p: doc.getElementById('setting-offline-progress-push'), note: doc.getElementById('setting-offline-finish-alert-note'), tick, win: dom.window };
}
const click = (el, win) => { el.checked = !el.checked; el.dispatchEvent(new win.Event('change', { bubbles: true })); };
{
    const n = note('default', 'granted');
    const t = await page({}, n);
    ok('page load: both OFF, and no permission question yet', !t.a.checked && !t.p.checked && n.calls === 0);
    click(t.a, t.win); await t.tick();
    ok('turning the finish switch on asks, then stores true, tells the account sync and the worker', n.calls === 1 && t.a.checked && t.storage._m[C.STORAGE_OFFLINE_FINISH_ALERT] === 'true' && t.told.includes(C.STORAGE_OFFLINE_FINISH_ALERT) && t.worker.length >= 1);
    click(t.a, t.win); await t.tick();
    ok('turning it off stores nothing (the default) and tells the sync', !(C.STORAGE_OFFLINE_FINISH_ALERT in t.storage._m) && t.told.filter((k) => k === C.STORAGE_OFFLINE_FINISH_ALERT).length === 2);
}
{
    const n = note('default', 'denied');
    const t = await page({}, n);
    click(t.a, t.win); await t.tick();
    ok('refused: the switch goes back off, nothing is stored as on, and the reason is shown', !t.a.checked && t.storage._m[C.STORAGE_OFFLINE_FINISH_ALERT] === undefined && /blocked|not allowed/i.test(t.note.textContent));
}
{
    const t = await page({}, undefined);
    ok('no notifications in this browser: the switch is disabled and says so', t.a.disabled && /cannot show notices/i.test(t.note.textContent));
}
{
    const t = await page({ [C.STORAGE_OFFLINE_FINISH_ALERT]: 'true' }, note('denied', 'denied'));
    ok('stored on but the browser now blocks notices: shown OFF (the person decides whether to clear it)', !t.a.checked);
}
{
    const t = await page({ [C.STORAGE_OFFLINE_PROGRESS_PUSH]: 'true' }, note('default', 'default'));
    ok('the card switch shows its stored choice', t.p.checked);
    click(t.p, t.win); await t.tick();
    ok('turning the card switch off stores nothing and tells the sync and the worker', !(C.STORAGE_OFFLINE_PROGRESS_PUSH in t.storage._m) && t.told.includes(C.STORAGE_OFFLINE_PROGRESS_PUSH) && t.worker.length === 1);
    click(t.p, t.win); await t.tick();
    ok('turning it on stores "true" and needs no browser permission', t.storage._m[C.STORAGE_OFFLINE_PROGRESS_PUSH] === 'true');
}

console.log('wiring (derived from the files)');
const files = (dir, out = []) => { for (const f of fs.readdirSync(dir, { withFileTypes: true })) { const p = path.join(dir, f.name); if (f.isDirectory()) files(p, out); else if (/\.js$/.test(f.name)) out.push(p); } return out; };
const askers = files(path.join(pub, 'js')).filter((f) => /\.requestPermission\(/.test(strip(fs.readFileSync(f, 'utf8')))).map((f) => path.basename(f)).sort();
ok('the only places that ask for notification permission are the push-subscribe module and this one', JSON.stringify(askers) === JSON.stringify(['offline-alerts.js', 'push-notifications.js']), askers.join(','));
const alertsSrc = strip(fs.readFileSync(path.join(pub, 'js/modules/offline-alerts.js'), 'utf8'));
ok('in this module the question is asked only inside askToTurnFinishAlertOn()', (alertsSrc.match(/\.requestPermission\(/g) || []).length === 1 && /async function askToTurnFinishAlertOn[\s\S]*?requestPermission\(/.test(alertsSrc));
const dl = strip(fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8'));
ok('start-up never asks for permission (downloads.js only passes the switches to the worker)', !/requestPermission/.test(dl) && /DOWNLOAD_MSG\.SETTINGS/.test(dl));
ok('leaving the page tells the worker only while something is running', /visibilityState === 'hidden' && hasRunningDownload\(\)\)\s*send\(\{ type: DOWNLOAD_MSG\.LEAVING/.test(dl));
const settingsJs = strip(fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
ok('Settings wires both switches and passes the account sync and the worker', /wireOfflineSwitches\(document, \{[\s\S]*?syncStorage[\s\S]*?tellWorker: \(\) => sendDownloadSettings/.test(settingsJs));
const settingsPhp = fs.readFileSync(path.join(pub, 'includes/pages/settings.php'), 'utf8');
ok('the Settings page has both controls and a registry badge for each (so the words say where each applies)', ['setting-offline-finish-alert', 'setting-offline-progress-push'].every((id) => settingsPhp.includes(`id="${id}"`)) && /settingsRegistryBadge\('offline\.finishAlert'\)/.test(settingsPhp) && /settingsRegistryBadge\('offline\.progressPush'\)/.test(settingsPhp));
ok('neither switch is pre-ticked in the page', !/id="setting-offline-(finish-alert|progress-push)"[^>]*\bchecked\b/.test(settingsPhp));
const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
ok('the worker shows a download notice only through the manager\'s own decision (showNotification appears for downloads only inside showAlert)', (sw.match(/showNotification\(plan\.title/g) || []).length === 1);
ok('the worker answers the two new messages and the three Background Fetch endings', ["'DOWNLOAD_SETTINGS'", "'DOWNLOAD_LEAVING'", "'backgroundfetchsuccess'", "'backgroundfetchfail'", "'backgroundfetchabort'"].every((x) => sw.includes(x)));
console.log(failed === 0 ? '\nAll offline alert assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
