/**
 * tests/test-history-controls.js - Pause history, Clear history and per-song remove in the browser (#2300 phase W14)
 *
 * ELI5
 * ----
 * Runs the real History module and the real sign-out check against a pretend server. It checks: a paused browser keeps no
 * list and sends no backlog; pausing tells the account first and the switch only moves when the account said yes; a clear or
 * a per-song remove that cannot reach the server is kept, sent again later, hidden from a pull in the meantime, and COUNTED
 * as unsent by the sign-out check (so it is never thrown away unasked); a person's waiting removals are set aside at sign-out
 * with the rest of their data, so they can never run on someone else's account.
 *
 * Detailed (rule #34): the lists of personal keys and of the sign-out parts come from the real modules, not from a list typed
 * here. Mutation proofs run at the bottom against copies of the source: counting the waiting removals taken out of the
 * sign-out check, the pause check taken out of recordView(), and the waiting-list key taken out of the personal keys each turn
 * a row red.
 *
 * Usage: node tests/test-history-controls.js
 */
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.join(__dirname, '..');
const JS = path.join(REPO, 'appWeb', 'public_html', 'js');
const url = (p) => pathToFileURL(p).href;
let failures = 0;
const check = (label, cond, detail = '') => { console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail)); if (!cond) failures++; };

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/' });
const { window } = dom;
Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, CustomEvent: window.CustomEvent, Event: window.Event });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

/* ---------- a pretend server ---------- */
const calls = [];
const world = { online: true, status: 200 };
globalThis.fetch = async (input, init = {}) => {
    const u = new URL(String(input), 'https://example.test/');
    const action = u.searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    if (!world.online) throw new TypeError('offline');
    calls.push({ action, body });
    const ok = world.status >= 200 && world.status < 300;
    return { ok, status: world.status, headers: { get: () => null }, json: async () => (ok ? { ok: true } : { reason: 'nope' }), clone() { return { json: async () => ({}) }; } };
};

const C = await import(url(path.join(JS, 'constants.js')));
const { History } = await import(url(path.join(JS, 'modules', 'history.js')) + '?t=' + Math.random());
const guard = await import(url(path.join(JS, 'modules', 'sign-out-guard.js')));
const owner = await import(url(path.join(JS, 'modules', 'account-data-owner.js')));
const { bindHistoryControlsRow } = await import(url(path.join(JS, 'modules', 'history-controls-row.js')));

let signedIn = true;
const toasts = [];
const mkApp = () => ({
    config: { apiUrl: '/api' },
    userAuth: { isLoggedIn: () => signedIn, authHeaders: () => ({ Authorization: 'Bearer x' }), mergeAskOpen: () => false },
    syncStorage() {},
    showToast: (m, t) => toasts.push([m, t]),
});
const reset = () => { localStorage.clear(); calls.length = 0; world.online = true; world.status = 200; signedIn = true; toasts.length = 0; };
const mk = () => { const app = mkApp(); const h = new History(app); app.history = h; return { app, h }; };
const seedList = (ids) => localStorage.setItem(C.STORAGE_HISTORY, JSON.stringify(ids.map((id) => ({ id, title: id, songbook: 'CP', number: 1, viewedAt: new Date().toISOString() }))));
const ids = (h) => h.getAll().map((x) => x.id);

console.log('\n1 - pause\n');
{
    reset(); const { h } = mk();
    h.recordView('CP-1', 'One', 'CP', 1);
    check('not paused: a view is added to the local list', ids(h).join() === 'CP-1');
    check('setPaused(true) tells the account first (song_history_pause {paused:true}) and then changes this browser',
        (await h.setPaused(true)) === true && calls.length === 1 && calls[0].action === 'song_history_pause' && calls[0].body.paused === true && localStorage.getItem(C.STORAGE_PAUSE_HISTORY) === 'true' && h.isPaused());
    h.recordView('CP-2', 'Two', 'CP', 2);
    check('paused: the browser keeps no new entry', ids(h).join() === 'CP-1');
    seedList(['CP-9']); localStorage.removeItem(C.STORAGE_HISTORY_BACKFILLED);
    calls.length = 0; await h.backfillToServer();
    check('paused: the backlog is not sent to the account', calls.length === 0);
    check('setPaused(false) resumes', (await h.setPaused(false)) === true && !h.isPaused() && calls[calls.length - 1].body.paused === false);
    h.recordView('CP-3', 'Three', 'CP', 3);
    check('resumed: views are added again', ids(h)[0] === 'CP-3');
}
{
    reset(); const { h } = mk(); world.status = 409;
    check('the account refuses: setPaused() is false and this browser is left as it was', (await h.setPaused(true)) === false && !h.isPaused() && localStorage.getItem(C.STORAGE_PAUSE_HISTORY) === null);
    world.status = 200; world.online = false;
    check('offline: setPaused() is false and nothing changed (the switch never disagrees with the account)', (await h.setPaused(true)) === false && !h.isPaused());
    signedIn = false; world.online = true; calls.length = 0;
    check('signed out: only this browser changes and no call is made', (await h.setPaused(true)) === true && h.isPaused() && calls.length === 0);
}

console.log('\n2 - remove one song and clear\n');
{
    reset(); const { h } = mk(); seedList(['CP-1', 'CP-2', 'CP-3']);
    check('removeOne: the song leaves the list and the account is told (song_history_remove)', (await h.removeOne('CP-2')) === true && ids(h).join() === 'CP-1,CP-3' && calls[0].action === 'song_history_remove' && calls[0].body.song_id === 'CP-2');
    check('nothing is waiting after a removal the account took', h.pendingCount() === 0);
    world.online = false;
    check('removeOne offline: false, the song still leaves the list, and the removal is kept', (await h.removeOne('CP-1')) === false && ids(h).join() === 'CP-3' && h.pendingCount() === 1);
    await h.removeOne('CP-1');
    check('the same removal is not kept twice', h.pendingCount() === 1);
    check('a pull cannot bring a waiting removal back', h._withoutPending([{ id: 'CP-1' }, { id: 'CP-3' }]).map((x) => x.id).join() === 'CP-3');
    world.online = true; calls.length = 0;
    check('flushNow() sends the waiting removal and empties the waiting list', (await h.flushNow()) === true && h.pendingCount() === 0 && calls.length === 1 && calls[0].body.song_id === 'CP-1');
}
{
    reset(); const { h } = mk(); seedList(['CP-1', 'CP-2']); world.online = false;
    await h.removeOne('CP-1');
    check('clear offline: false, the local list is emptied and ONE clear is kept (it replaces earlier removals)', (await h.clearAll()) === false && ids(h).length === 0 && h.pendingCount() === 1 && JSON.parse(localStorage.getItem(C.STORAGE_HISTORY_OPS_UNSENT))[0].op === 'clear');
    check('a waiting clear hides everything a pull brings', h._withoutPending([{ id: 'CP-7' }]).length === 0);
    world.online = true; world.status = 500; calls.length = 0;
    check('the server fails (500): the clear stays waiting', (await h.flushNow()) === false && h.pendingCount() === 1);
    world.status = 200; calls.length = 0;
    check('then it is sent, as song_history_clear, and the waiting list is empty', (await h.flushNow()) === true && h.pendingCount() === 0 && calls[0].action === 'song_history_clear');
    signedIn = false; await h.clearAll();
    check('signed out: a clear is local only, nothing is kept for later', h.pendingCount() === 0);
}

console.log('\n3 - a waiting removal counts as unsent at sign-out\n');
{
    reset(); const { app, h } = mk(); world.online = false; await h.clearAll();
    const c = await guard.countUnsentChanges(app, { queueCount: async () => 0, undoCount: () => 0 });
    check('the sign-out check counts the waiting clear (one change, in its own part)', c.total === 1 && c.parts.historyOps === 1, JSON.stringify(c));
    let asked = 0;
    const r = await guard.confirmSignOut({ ...app, showChoice: async () => { asked++; return 'option1'; } }, { flush: async () => {}, count: async () => c });
    check('so the person is asked (and "Try again" does not sign them out)', asked >= 1 && r === 'stay');
    world.online = true;
    await guard.flushEverything(app, { dropMarkers: async () => {} });
    check('flushEverything() sends it, after which nothing is left to count', h.pendingCount() === 0 && (await guard.countUnsentChanges(app, { queueCount: async () => 0, undoCount: () => 0 })).total === 0);
}

console.log('\n4 - set aside at sign-out, never run on someone else\'s account\n');
check('the waiting list and the pause choice are in the personal keys that sign-out sets aside (read from the real module)',
    owner.PERSONAL_DATA_KEYS.includes(C.STORAGE_HISTORY_OPS_UNSENT) && owner.PERSONAL_DATA_KEYS.includes(C.STORAGE_PAUSE_HISTORY));
{
    reset(); const { h } = mk(); world.online = false; await h.clearAll();
    localStorage.setItem(C.STORAGE_PAUSE_HISTORY, 'true');
    owner.clearPersonalDataAtSignOut(localStorage);
    check('after sign-out clearing, neither is left in the browser', localStorage.getItem(C.STORAGE_HISTORY_OPS_UNSENT) === null && localStorage.getItem(C.STORAGE_PAUSE_HISTORY) === null);
}

console.log('\n5 - the settings card\n');
{
    reset(); const { app } = mk();
    document.body.innerHTML = '<input type="checkbox" id="setting-pause-history"><button id="setting-clear-history-btn"></button><div id="recent-songs-section"></div>';
    let asked = 0; let answer = false;
    bindHistoryControlsRow(document, app, localStorage, { confirm: async () => { asked++; return answer; } });
    const t = document.getElementById('setting-pause-history');
    t.checked = true; t.dispatchEvent(new window.Event('change')); await new Promise((r) => setTimeout(r, 20));
    check('switching it on pauses (the account is told)', calls.some((c) => c.action === 'song_history_pause' && c.body.paused === true) && localStorage.getItem(C.STORAGE_PAUSE_HISTORY) === 'true');
    world.status = 409; calls.length = 0;
    t.checked = false; t.dispatchEvent(new window.Event('change')); await new Promise((r) => setTimeout(r, 20));
    check('when the account refuses, the switch goes back to what is stored and the person is told', t.checked === true && toasts.some(([, k]) => k === 'warning'));
    world.status = 200; calls.length = 0; seedList(['CP-1']);
    document.getElementById('setting-clear-history-btn').click(); await new Promise((r) => setTimeout(r, 20));
    check('Clear history asks first, and "no" changes nothing', asked === 1 && calls.length === 0 && localStorage.getItem(C.STORAGE_HISTORY) !== null);
    answer = true;
    document.getElementById('setting-clear-history-btn').click(); await new Promise((r) => setTimeout(r, 20));
    check('"yes" clears the list and the account', calls.some((c) => c.action === 'song_history_clear') && localStorage.getItem(C.STORAGE_HISTORY) === null);
}

console.log('\n6 - the tree\n');
const settingsPhp = fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', 'includes', 'pages', 'settings.php'), 'utf8');
const historySrc = fs.readFileSync(path.join(JS, 'modules', 'history.js'), 'utf8');
const settingsJs = fs.readFileSync(path.join(JS, 'modules', 'settings.js'), 'utf8');
check('the settings page has the switch, the button and the registry badge for the pause', /id="setting-pause-history"/.test(settingsPhp) && /id="setting-clear-history-btn"/.test(settingsPhp) && /settingsRegistryBadge\('privacy\.pauseHistory'\)/.test(settingsPhp));
check('settings.js wires the card from the router-loaded module (no script in the fragment)', /bindHistoryControlsRow\(document/.test(settingsJs) && !/<script/.test(settingsPhp.slice(settingsPhp.indexOf('VIEWING HISTORY'), settingsPhp.indexOf('VIEWING HISTORY') + 3000)));
check('no native alert() or confirm() in the new code', ![historySrc, fs.readFileSync(path.join(JS, 'modules', 'history-controls-row.js'), 'utf8')].some((s) => /(^|[^.\w])(alert|confirm)\s*\(/.test(s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, ''))));
check('every home-page row has a remove button wired to removeOne()', /data-history-remove/.test(historySrc) && /this\.removeOne\(/.test(historySrc));

console.log('\n7 - mutation proofs (each damages a COPY of the source and must turn a row red)\n');
async function withMutated(rel, edit, fn) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'hist-mut-'));
    try {
        const copyRoot = path.join(dir, 'js');
        fs.cpSync(JS, copyRoot, { recursive: true });
        const f = path.join(copyRoot, rel);
        const before = fs.readFileSync(f, 'utf8');
        const after = edit(before);
        if (after === before) throw new Error('the mutation did not change ' + rel);
        fs.writeFileSync(f, after);
        return await fn(copyRoot);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }
}
{
    const red1 = await withMutated(path.join('modules', 'sign-out-guard.js'), (s) => s.replace('parts.historyOps = safely(() => app?.history?.pendingCount?.() || 0) || 0;', 'parts.historyOps = 0;'), async (root) => {
        const g = await import(url(path.join(root, 'modules', 'sign-out-guard.js')) + '?m=1');
        reset(); const { app } = mk(); world.online = false; await app.history.clearAll();
        return (await g.countUnsentChanges(app, { queueCount: async () => 0, undoCount: () => 0 })).total === 0;
    });
    check('MUTATION (the sign-out check stops counting waiting removals): the count is wrongly 0, so section 3 goes red', red1 === true);
    const red2 = await withMutated(path.join('modules', 'history.js'), (s) => s.replace('if (this.isPaused()) return;   /* W14: paused', '/* MUTATED */   /* W14: paused'), async (root) => {
        const m = await import(url(path.join(root, 'modules', 'history.js')) + '?m=2');
        reset(); const app = mkApp(); const h = new m.History(app); app.history = h; await h.setPaused(true); h.recordView('CP-5', 'Five', 'CP', 5);
        return h.getAll().length === 1;
    });
    check('MUTATION (recordView ignores the pause): a paused browser keeps an entry, so section 1 goes red', red2 === true);
    const red3 = await withMutated(path.join('modules', 'account-data-owner.js'), (s) => s.replace('    STORAGE_PAUSE_HISTORY, STORAGE_HISTORY_OPS_UNSENT,\n', ''), async (root) => {
        const o = await import(url(path.join(root, 'modules', 'account-data-owner.js')) + '?m=3');
        return !o.PERSONAL_DATA_KEYS.includes('ihymns_history_ops_unsent');
    });
    check('MUTATION (the waiting list leaves the personal keys): it would survive sign-out, so section 4 goes red', red3 === true);
}

console.log(failures === 0 ? '\nOK' : '\n' + failures + ' FAILED');
process.exit(failures === 0 ? 0 : 1);
