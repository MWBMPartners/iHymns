/**
 * iHymns — "Ready for Worship" check (#2305, D-037 extras, plan phase W7)
 *
 * ELI5: before a service the leader taps "Ready for Worship" and is told, in
 * words, whether every song is saved on the device so it works with no signal,
 * with one button to save the missing ones. This runs the REAL modules (pure
 * logic, the save/look-again loop with a pretend cache and worker, and the
 * dialog in a pretend browser) and reads the real source for the things a
 * person cannot see: it saves into the same store as the Save Offline button,
 * makes no network request of its own (rule #31), is torn down first on every
 * navigation (rule #32), and is reachable from both the set list and the List sheet.
 *
 * MUTATION PROOFS (break, see red, restore) are at the bottom: each rule is
 * re-checked against deliberately broken source and must fail.
 *
 *   node tests/test-service-ready.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = join(here, '..', 'appWeb', 'public_html');
const MODULES = join(PUB, 'js', 'modules');
const read = (p) => readFileSync(p, 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);
const ready = await import(pathToFileURL(join(MODULES, 'service-ready.js')).href);
const readySrc = read(join(MODULES, 'service-ready.js'));
const modSrc = read(join(MODULES, 'service-mode.js'));
const setlistSrc = read(join(MODULES, 'setlist.js'));
const offlineSrc = read(join(MODULES, 'offline-ui.js'));
const settingsSrc = read(join(MODULES, 'settings.js'));

console.log('1 — pure logic (real service-run.js)');
const order = run.buildRunningOrder(['A-1', 'cue:prayer', 'B-2', 'A-1', 'C-3'], { 'A-1': 'Amazing Grace', 'B-2': 'How Great' });
const songs = run.readySongs(order);
check('cue cards are not checked and a repeated song is checked once, in order', songs.map((s) => s.id).join() === 'A-1,B-2,C-3');
check('titles carry through, missing titles are null', songs[0].title === 'Amazing Grace' && songs[2].title === null);
check('rubbish order gives nothing', run.readySongs(null).length === 0 && run.readySongs([null, { id: 5 }]).length === 0);
const sum = run.readySummary(songs, new Set(['A-1']));
check('summary counts saved and missing', sum.total === 3 && sum.saved === 1 && sum.missing.map((m) => m.id).join() === 'B-2,C-3' && sum.ready === false);
check('all saved is ready', run.readySummary(songs, new Set(['A-1', 'B-2', 'C-3'])).ready === true);
check('an empty list is never "ready"', run.readySummary([], new Set()).ready === false);
check('headline when ready', run.readyHeadline(run.readySummary(songs, new Set(['A-1', 'B-2', 'C-3']))) === 'Ready. All 3 songs are saved on this device.');
check('headline when some are missing', run.readyHeadline(sum) === '1 of 3 songs are saved on this device. 2 are not saved yet.');
check('headline for one missing uses "is"', run.readyHeadline(run.readySummary(songs, new Set(['A-1', 'B-2']))).endsWith('1 is not saved yet.'));
check('headline for no songs', /no songs/.test(run.readyHeadline(run.readySummary([], new Set()))));
check('the saved address is the one the Save Offline button uses', run.readySongUrl('A 1') === '/api?page=song&id=A%201'
    && settingsSrc.includes('`/api?page=song&id=${encodeURIComponent(songId)}`') && offlineSrc.includes('`/api?page=song&id=${encodeURIComponent(songId)}`'));

console.log('\n2 — looking and saving (real service-ready.js, pretend cache and worker)');
const store = new Set([run.readySongUrl('A-1')]);
const match = async (u) => (store.has(u) ? {} : undefined);
const found = await ready.findSavedSongs(['A-1', 'B-2'], match);
check('finds only what is in the cache', found.has('A-1') && !found.has('B-2'));
check('a cache that throws counts as not saved', (await ready.findSavedSongs(['A-1'], async () => { throw new Error('x'); })).size === 0);
const posted = [];
const worker = { postMessage: (m) => { posted.push(m); if (m.id !== 'never') store.add(m.url); } };
ready.requestSave(['B-2', 'C-3'], worker);
check('asks the worker with the deliberate-save flag, one message per song',
    posted.length === 2 && posted.every((m) => m.type === 'CACHE_SONG' && m.saved === true) && posted[0].url === run.readySongUrl('B-2'));
store.clear();
const left = await ready.saveMissingSongs({ ids: ['B-2', 'C-3'], worker, match, wait: async () => {}, alive: () => true });
check('saves then looks again, nothing left', left.size === 0 && store.has(run.readySongUrl('C-3')));
const stuck = await ready.saveMissingSongs({ ids: ['Z-9'], worker: { postMessage() {} }, match, wait: async () => {}, alive: () => true, tries: 3 });
check('a song that never arrives is reported as left, after a bounded number of looks', stuck.has('Z-9'));
let looks = 0;
await ready.saveMissingSongs({ ids: ['Z-9'], worker: { postMessage() {} }, match: async () => { looks++; return undefined; }, wait: async () => {}, alive: () => true, tries: 4 });
check('it stops looking at the limit', looks === 4);
let alive = true, looks2 = 0;
await ready.saveMissingSongs({ ids: ['Z-9'], worker: { postMessage() {} }, match: async () => { looks2++; alive = false; return undefined; }, wait: async () => {}, alive: () => alive, tries: 50 });
check('it stops looking when the screen has gone', looks2 === 1);

console.log('\n3 — the dialog (real service-mode.js, pretend browser)');
const dom = new JSDOM('<!doctype html><body><button id="opener">x</button></body>');
globalThis.window = dom.window; globalThis.document = dom.window.document;
const ui = await import(pathToFileURL(join(MODULES, 'service-mode.js')).href);
let saves = 0;
const dlg = ui.openReadyDialog({ name: 'Sunday', onSave: () => { saves++; } });
dlg.update({ headline: run.readyHeadline(sum), rows: sum.rows, missing: 2, busy: false });
const el = document.getElementById('service-ready-dialog');
check('a labelled modal dialog', el.getAttribute('role') === 'dialog' && el.getAttribute('aria-modal') === 'true' && !!document.getElementById(el.getAttribute('aria-labelledby')));
check('the headline is a polite live region', el.querySelector('[data-ready-headline]').getAttribute('role') === 'status' && el.querySelector('[data-ready-headline]').getAttribute('aria-live') === 'polite');
check('each song says Saved or Not saved in words', [...el.querySelectorAll('.service-ready-row')].map((r) => r.querySelector('.service-ready-state').textContent).join() === 'Saved,Not saved,Not saved');
check('the tick and cross are hidden from a screen reader (the words carry it)', [...el.querySelectorAll('.service-ready-mark')].every((m) => m.getAttribute('aria-hidden') === 'true'));
const saveBtn = el.querySelector('[data-ready-save]');
check('the save button shows while songs are missing and fires', saveBtn.hidden === false && (saveBtn.click(), saves === 1));
dlg.update({ headline: 'x', rows: sum.rows, missing: 2, busy: true });
check('it is disabled and says Saving while busy', saveBtn.disabled === true && /Saving/.test(saveBtn.textContent));
dlg.update({ headline: 'Ready', rows: sum.rows.map((r) => ({ ...r, saved: true })), missing: 0, busy: false });
check('the save button hides once nothing is missing', saveBtn.hidden === true);
el.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape closes it', !document.getElementById('service-ready-dialog'));
ui.openReadyDialog({ name: 'S', onSave() {} });
ui.teardownServiceUi();
check('the shared teardown removes it (rule #32)', !document.getElementById('service-ready-dialog'));

console.log('\n4 — source rules');
const ids = (src) => [...strip(src).matchAll(/\bid\s*=\s*["']([a-z-]+)["']|openDialog\(\s*'([a-z-]+)'/g)].map((m) => m[1] || m[2]);
const overlayList = (/SERVICE_OVERLAY_IDS\s*=\s*\[([^\]]*)\]/.exec(modSrc)?.[1] || '');
const dialogIds = [...strip(modSrc).matchAll(/openDialog\(\s*'([a-z-]+)'/g)].map((m) => m[1]);
const rules = {
    teardownLists: (m) => dialogIds.every((id) => (/SERVICE_OVERLAY_IDS\s*=\s*\[([^\]]*)\]/.exec(m)?.[1] || '').includes(`'${id}'`)),
    noFetch: (s) => !/\bfetch\s*\(|apiFetch|XMLHttpRequest|sendBeacon/.test(strip(s)),
    savedFlag: (s) => /saved:\s*true/.test(strip(s)),
    bothEntrances: (s) => /#setlist-ready-btn/.test(strip(s)) && /onReady:\s*\(\)\s*=>\s*this\._openReadyCheck/.test(strip(s)),
    noInlineScript: (s) => !/<script/i.test(strip(s)),
    liveRegion: (m) => /role="status" aria-live="polite" data-ready-headline/.test(m),
};
check('every dialog id service-mode.js opens is in the teardown list (derived from the source)', dialogIds.includes('service-ready-dialog') && rules.teardownLists(modSrc), overlayList);
check('service-ready.js makes no network request of its own (rule #31)', rules.noFetch(readySrc));
check('it saves into the deliberate-save bucket', rules.savedFlag(readySrc));
check('reachable from the set list page and from the List sheet', rules.bothEntrances(setlistSrc));
check('no inline script anywhere in the new code (rule #30)', rules.noInlineScript(readySrc) && rules.noInlineScript(modSrc));
check('the headline is a live region', rules.liveRegion(modSrc));
const css = strip(read(join(PUB, 'css', 'app.css')));
check('the dialog buttons reuse the 44px end-screen button class', /setlist-end-btn/.test(modSrc.slice(modSrc.indexOf('openReadyDialog'))) && /\.setlist-end-btn \{[^}]*min-height: 44px/.test(css));

console.log('\n5 — mutation proofs (each rule must go red on broken source)');
const mut = (label, rule, src, from, to) => {
    const broken = src.replace(from, to);
    check(`${label}: source really changed`, broken !== src);
    check(`${label}: rule goes red`, rule(broken) === false);
};
mut('dropping the teardown id', rules.teardownLists, modSrc, ", 'service-ready-dialog'", '');
mut('a fetch sneaks into service-ready.js', rules.noFetch, readySrc, 'const saved = new Set();', 'const saved = new Set(); fetch("/x");');
mut('losing the saved flag', rules.savedFlag, readySrc, 'url: readySongUrl(id), saved: true', 'url: readySongUrl(id), saved: false');
mut('losing the List sheet entrance', rules.bothEntrances, setlistSrc, 'onReady: () => this._openReadyCheck', 'onReadyX: () => this._openReadyCheck');
mut('losing the set list button', rules.bothEntrances, setlistSrc, "'#setlist-ready-btn'", "'#setlist-readyx-btn'");
mut('losing the live region', rules.liveRegion, modSrc, 'role="status" aria-live="polite" data-ready-headline', 'aria-live="polite" data-ready-headline');
check('an empty list counted as ready would be caught', run.readySummary([], new Set()).ready === false && run.readySummary([{ id: 'a', title: null }], new Set()).ready === false);

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
console.log('\nAll Ready for Worship assertions passed.');
