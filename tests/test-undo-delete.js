/**
 * iHymns — Undo for deletes (#2289, D-025 item 9, plan P11)
 * ==========================================================
 * ELI5: deleting a musician, tune, publisher, link or credit now waits ten
 * seconds with an "Undo" message. This test drives the REAL
 * js/modules/undo-delete.js (and the real toast.js) under jsdom with a fake
 * clock, and then reads the tree to prove every page that uses the Undo window
 * is wired to a server that can answer it (rule #34: derived, not typed).
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. sending the commit at once instead of after the window      -> "no request before ten seconds" red
 *   2. Undo not clearing the timer                                  -> "Undo cancels: nothing is ever sent" red
 *   3. pagehide not sending with keepalive                          -> "leaving the page sends it at once, with keepalive" red
 *   4. a failed commit not restoring the row                        -> "a failed delete puts the row back" red
 *   5. removing the 409 pass-through (always reporting ok)          -> "a 409 is a failure" red
 *   6. dropping one page's `registryDelete(` call                   -> "every page ... wired" red
 *   7. renaming data-tune-id on the tunes row                       -> "row attribute the page script looks up" red
 *   8. deleting the `onAction` button from toast.js                 -> "toast action button" red
 *   9. dropping `deferDelete` from credits-tab.js                   -> "credits tab offers Undo" red
 *
 * Usage: node tests/test-undo-delete.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

/** live code only: comments (block, HTML and whole-line) removed so a sentence that MENTIONS confirm() cannot trip a check */
const liveCode = (t) => stripBlockComments(stripHtmlComments(t, ' '), ' ').split('\n').filter((l) => !/^\s*(\/\/|\*|#)/.test(l)).join('\n');

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const MODULE = path.join(PUB, 'js', 'modules', 'undo-delete.js');

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
}
const tick = () => new Promise((r) => setTimeout(r, 0));
const src = (rel) => fs.readFileSync(path.join(PUB, rel), 'utf8');

const dom = new JSDOM('<!doctype html><body><table><tbody id="rows"><tr id="r1"><td>one</td></tr></tbody></table><form id="f" method="POST" action="/manage/tunes"><input name="id" value="7"><input name="action" value="delete"><input name="csrf_token" value="tok"></form></body>', { url: 'http://localhost/manage/tunes' });
const { window } = dom;
for (const k of ['window', 'document', 'Element', 'FormData', 'Event']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}
const mod = await import(pathToFileURL(MODULE).href);

/* ---- fake clock + fake toast ---- */
let timers = [];
let now = 0;
const setTimer = (fn, ms) => { const t = { fn, at: now + ms, live: true }; timers.push(t); return t; };
const clearTimer = (t) => { if (t) t.live = false; };
const advance = async (ms) => {
    now += ms;
    for (const t of timers.filter((x) => x.live && x.at <= now)) { t.live = false; t.fn(); }
    await tick();
};
let toasts = [];
const toast = { show(msg, type, ms, action) { const inst = { hidden: false, hide() { this.hidden = true; } }; toasts.push({ msg, type, ms, action, inst }); return inst; } };
const noToast = { show() { return null; } };
const reset = () => { timers = []; toasts = []; now = 0; };
const row = () => window.document.getElementById('r1');

ok('the window is ten seconds', mod.UNDO_WINDOW_MS === 10000);

/* ---- server delete: waits, then commits ---- */
reset();
let commits = [];
let h = mod.deferDelete({ label: 'tune "A"', elements: row(), commit: async (o) => { commits.push(o); return { ok: true, message: 'Tune deleted.' }; }, onCommitted: () => row().remove() }, { win: window, toast, setTimer, clearTimer });
ok('the row is hidden at once', row().classList.contains(mod.HIDDEN_CLASS));
ok('an "Undo" message is shown for ten seconds', toasts.length === 1 && toasts[0].action.actionLabel === 'Undo' && toasts[0].ms === 10000 && /Deleted tune "A"\./.test(toasts[0].msg));
await advance(9999);
ok('no request before ten seconds', commits.length === 0 && h.state() === 'pending');
await advance(2);
ok('after ten seconds the delete is sent once (not keepalive)', commits.length === 1 && commits[0].keepalive === false && h.state() === 'done');
ok('on success the row is removed for good and the server message is shown', window.document.getElementById('r1') === null && toasts.some((t) => t.msg === 'Tune deleted.'));

/* ---- Undo ---- */
window.document.getElementById('rows').innerHTML = '<tr id="r1"><td>one</td></tr>';
reset(); commits = []; let restored = 0;
h = mod.deferDelete({ label: 'x', elements: row(), commit: async (o) => { commits.push(o); return true; }, restore: () => { restored++; } }, { win: window, toast, setTimer, clearTimer });
await advance(4000);
toasts[0].action.onAction();
ok('Undo shows the row again, calls restore and closes the message', !row().classList.contains(mod.HIDDEN_CLASS) && restored === 1 && toasts[0].inst.hidden === true);
await advance(60000);
ok('Undo cancels: nothing is ever sent', commits.length === 0 && h.state() === 'undone');
ok('a second Undo does nothing', h.undo() === false && restored === 1);

/* ---- leaving the page ---- */
reset(); commits = [];
h = mod.deferDelete({ label: 'x', elements: row(), commit: async (o) => { commits.push(o); return true; } }, { win: window, toast, setTimer, clearTimer });
window.dispatchEvent(new window.Event('pagehide'));
await tick();
ok('leaving the page sends it at once, with keepalive', commits.length === 1 && commits[0].keepalive === true);
await advance(20000);
ok('and it is not sent a second time by the timer', commits.length === 1);

/* ---- failure ---- */
reset(); commits = []; restored = 0;
h = mod.deferDelete({ label: 'tune "B"', elements: row(), commit: async () => ({ ok: false, status: 409, message: 'Still cited.' }), restore: () => { restored++; } }, { win: window, toast, setTimer, clearTimer });
await advance(10001);
ok('a failed delete puts the row back', !row().classList.contains(mod.HIDDEN_CLASS) && restored === 1 && h.state() === 'failed');
ok('and tells the person why', toasts.some((t) => t.type === 'error' && /Could not delete tune "B"/.test(t.msg) && /Still cited\./.test(t.msg)));
reset();
h = mod.deferDelete({ label: 'c', elements: row(), commit: async () => { throw new Error('boom'); } }, { win: window, toast, setTimer, clearTimer });
await advance(10001);
ok('a commit that throws is also put back', !row().classList.contains(mod.HIDDEN_CLASS) && h.state() === 'failed');

/* ---- no toast: never leave a hidden row waiting with no Undo ---- */
reset(); commits = [];
mod.deferDelete({ label: 'z', elements: row(), commit: async (o) => { commits.push(o); return true; } }, { win: window, toast: noToast, setTimer, clearTimer });
await tick();
ok('with no way to show Undo a server delete is sent at once', commits.length === 1);

/* ---- local delete (link / credit) ---- */
reset();
window.document.getElementById('rows').innerHTML = '<tr id="a"></tr><tr id="b"></tr><tr id="c"></tr>';
let changes = 0;
window.document.addEventListener('change', () => { changes++; });
const b = window.document.getElementById('b');
mod.removeWithUndo(b, { label: 'link' }, { win: window, toast, setTimer, clearTimer });
ok('a local remove takes the element out at once', window.document.getElementById('b') === null && /Removed link\./.test(toasts[0].msg));
toasts[0].action.onAction();
const order = Array.from(window.document.getElementById('rows').children).map((e) => e.id).join('');
ok('Undo puts it back in the same place', order === 'abc', order);
ok('and fires a change so the editor sees it', changes === 1);
reset();
const c = window.document.getElementById('c');
mod.removeWithUndo(c, { label: 'link' }, { win: window, toast, setTimer, clearTimer });
await advance(60000);
ok('a local remove never sends anything by itself', window.document.getElementById('c') === null);

/* ---- the background POST ---- */
let seen = null;
const fakeFetch = async (url, init) => { seen = { url, init }; return { ok: false, status: 409, json: async () => ({ ok: false, message: 'Cited.' }) }; };
const fd = new window.FormData(window.document.getElementById('f'));
let r = await mod.postRegistryDelete('/manage/tunes', fd, { keepalive: true }, fakeFetch);
ok('the POST carries the form, the XHR header, and keepalive', seen.init.method === 'POST' && seen.init.body === fd && seen.init.headers['X-Requested-With'] === 'XMLHttpRequest' && seen.init.keepalive === true && seen.init.credentials === 'same-origin');
ok('a 409 is a failure (the caller reads the status)', r.ok === false && r.status === 409 && r.message === 'Cited.');
r = await mod.postRegistryDelete('/x', fd, {}, async () => ({ ok: true, status: 200, json: async () => ({ ok: true, message: 'Done' }) }));
ok('a 200 is success', r.ok === true && r.status === 200);
r = await mod.postRegistryDelete('/x', fd, {}, async () => { throw new Error('offline'); });
ok('a network error never throws', r.ok === false && r.status === 0);
r = await mod.postRegistryDelete('/x', fd, {}, async () => ({ ok: true, status: 200, json: async () => { throw new Error('html'); } }));
ok('an answer that is not JSON still counts by its status', r.ok === true);

/* ---- registryDelete wiring over a real form ---- */
reset();
window.document.getElementById('rows').innerHTML = '<tr id="t7" data-tune-id="7"></tr>';
let posted = null;
const regFetch = async (url, init) => { posted = { url, init }; return { ok: true, status: 200, json: async () => ({ ok: true, message: 'gone' }) }; };
const form = window.document.getElementById('f');
const took = mod.registryDelete(form, { noun: 'tune', nameOf: () => 'Old Hundredth', findRow: (id) => window.document.querySelector(`tr[data-tune-id="${id}"]`) }, { win: window, toast, setTimer, clearTimer, fetch: regFetch });
ok('registryDelete takes over, hides the row and names the thing', took === true && window.document.getElementById('t7').classList.contains(mod.HIDDEN_CLASS) && /tune \u201cOld Hundredth\u201d/.test(toasts[0].msg));
await advance(10001);
ok('then posts the form snapshot to the form action', posted && posted.url === '/manage/tunes' && posted.init.body.get('id') === '7' && posted.init.body.get('action') === 'delete');
ok('a row it cannot find is left to the normal form', mod.registryDelete(form, { noun: 't', nameOf: () => '', findRow: () => null }, { win: window, toast, setTimer, clearTimer, fetch: regFetch }) === false);
ok('with no toast it is left to the normal form', mod.registryDelete(form, { noun: 't', nameOf: () => '', findRow: () => window.document.body }, { win: window, toast: null, setTimer, clearTimer, fetch: regFetch }) === false);

/* ---- toast.js: the action button (real file, jsdom + a Bootstrap stand-in) ---- */
{
    const d2 = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/', runScripts: 'outside-only' });
    let hid = 0;
    d2.window.bootstrap = { Toast: function () { this.show = () => {}; this.hide = () => { hid++; }; } };
    d2.window.eval(src('js/modules/toast.js'));
    d2.window.iHymnsToast.show('Deleted x.', 'info', 10000, { actionLabel: 'Undo', onAction: () => { d2.window.__pressed = true; } });
    const b2 = d2.window.document.querySelector('.toast-action');
    ok('toast action button exists with the label as text', !!b2 && b2.textContent === 'Undo');
    b2.click();
    ok('pressing it runs the action and closes the toast', d2.window.__pressed === true && hid === 1);
    d2.window.iHymnsToast.show('<b>x</b>', 'info', 1000, { actionLabel: '<i>U</i>', onAction: () => {} });
    ok('label and message are text, never markup', d2.window.document.querySelectorAll('.toast-action i, .toast-body b').length === 0);
    d2.window.iHymnsToast.show('plain', 'info');
    ok('a toast with no action has no button (old callers unchanged)', d2.window.document.querySelectorAll('.toast').length === 3 && d2.window.document.querySelectorAll('.toast-action').length === 2);
}

/* ---- tree-derived wiring (rule #34) ---- */
function walk(dir, out = []) {
    for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
        if (ent.isDirectory()) { if (!['vendor', 'protos', 'node_modules'].includes(ent.name)) walk(path.join(dir, ent.name), out); }
        else if (/\.(php|js)$/.test(ent.name)) out.push(path.join(dir, ent.name));
    }
    return out;
}
const all = walk(PUB).map((abs) => ({ rel: path.relative(PUB, abs).split(path.sep).join('/'), text: fs.readFileSync(abs, 'utf8') }));
const users = all.filter((f) => f.rel.startsWith('manage/') && f.rel.endsWith('.php') && /iHymnsUndo\.registryDelete\(/.test(f.text));
ok('the pages that use the Undo window were derived from the tree (musicians, tunes, publishers)',
    ['manage/musicians.php', 'manage/tunes.php', 'manage/publishers.php'].every((p) => users.some((u) => u.rel === p)), users.map((u) => u.rel).join(','));
for (const u of users) {
    const code = stripBlockComments(u.text);
    const modalId = (code.match(/getElementById\('([A-Za-z]+DeleteModal)'\)/) || [])[1];
    ok(`${u.rel}: names the delete modal its form lives in`, !!modalId && new RegExp(`id="${modalId}"`).test(code));
    ok(`${u.rel}: does not call preventDefault unless the module took over`, /if \(took\) e\.preventDefault\(\)/.test(code));
    ok(`${u.rel}: answers a background delete in JSON (requires the shared partial and uses it)`, /admin-json-action\.php/.test(code) && /adminActionWantsJson\(\)/.test(code) && /adminActionRespondJson\(/.test(code));
    const rowAttr = (code.match(/tr\[(data-[a-z-]+)="/) || [])[1];
    if (rowAttr) ok(`${u.rel}: the row attribute the page script looks up (${rowAttr}) is on the table row`, new RegExp(`<tr[^>]*${rowAttr}=`).test(code));
    else ok(`${u.rel}: finds the row through its data-person JSON`, /tr\[data-person\]/.test(code) && /registry_id/.test(code));
}
const footer = src('manage/includes/admin-footer.php');
ok('every admin page loads undo-delete.js (admin-footer.php)', /js\/modules\/undo-delete\.js/.test(footer));
const toastSrc = src('js/modules/toast.js');
ok('toast.js has the action button and keeps the old two-argument form', /actionLabel/.test(toastSrc) && /onAction/.test(toastSrc) && /function show\(message, type, duration, action\)/.test(toastSrc));
const links = stripBlockComments(src('manage/editor/v2/links-tab.js'));
ok('the v2 links tab asks the shared editor for Undo on remove', /undoRemove:\s*true/.test(links));
const shared = stripBlockComments(src('js/modules/external-links-editor.js'));
ok('the shared links editor offers Undo only when asked (opt-in)', /opts\.undoRemove && window\.iHymnsUndo/.test(shared) && /removeWithUndo\(card/.test(shared));
const mus = stripBlockComments(src('manage/musicians.php'));
ok('the musician drawer offers Undo for a removed link row', /mus-link-row'\) && window\.iHymnsUndo/.test(mus) && /removeWithUndo\(row/.test(mus));
const cred = stripBlockComments(src('manage/editor/v2/credits-tab.js'));
ok('the credits tab offers Undo and queues the delete instead of sending it', /iHymnsUndo\.deferDelete\(/.test(cred) && /pw\.queue\(delKey/.test(cred) && !/await api\.deleteCredit\(songId, role, credit\.id\); \}\s*catch \(e\) \{ toast\('Could not delete credit: ' \+ e\.message, 'danger'\); \}\s*\}\s*\}/.test(cred));
for (const rel of ['manage/musicians.php', 'manage/tunes.php', 'manage/publishers.php']) {
    ok(`${rel}: no native alert( or confirm( left`, !/(^|[^\w$.])(?:window\.)?(?:alert|confirm)\s*\(/m.test(liveCode(src(rel))) && !/on\w+="[^"]*confirm\(/.test(liveCode(src(rel))));
}

/* ======================================================================
 * The public site: Undo for deleting a set list or a favourite (#2300 W7)
 * ====================================================================== */
console.log('\n-- the public site: set lists and favourites --');
{
    const acct = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'account-undo.js')).href);
    const guard = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'sign-out-guard.js')).href);
    window.document.body.insertAdjacentHTML('beforeend', '<input id="typing"><div id="lists"><div id="l1" class="song-list-item">one</div><div id="l2" class="song-list-item">two</div></div>');
    const el = (id) => window.document.getElementById(id);
    const shown = [];
    const app = { showToast(msg, type, ms, action) { const inst = { hidden: false, hide() { this.hidden = true; } }; shown.push({ msg, type, ms, action, inst }); return inst; } };
    const deps = { win: window, setTimer, clearTimer };
    const waitingCount = async () => (await guard.countUnsentChanges({}, { queueCount: async () => 0, storage: new Map() })).parts.undoWaiting;

    /* one list: hidden at once, Undo for ten seconds, then really deleted */
    reset(); shown.length = 0;
    let gone = []; let back = 0;
    const h1 = acct.deferAccountDelete(app, { label: 'set list "A"', elements: el('l1'), commit: () => { gone.push('A'); return true; }, restore: () => { back++; } }, deps);
    ok('a delete shows an Undo message for ten seconds', shown.length === 1 && shown[0].ms === 10000 && shown[0].action && shown[0].action.actionLabel === 'Undo' && /Deleted set list "A"\./.test(shown[0].msg));
    ok('the row is hidden at once and nothing is deleted yet', el('l1').classList.contains(mod.HIDDEN_CLASS) && gone.length === 0);
    ok('while it waits it counts as one unsent change at sign-out', acct.pendingUndoCount() === 1 && (await waitingCount()) === 1);
    await advance(10001);
    ok('after ten seconds the delete is carried out once', gone.length === 1 && h1.state() === 'done');
    ok('and it no longer counts as waiting', acct.pendingUndoCount() === 0 && (await waitingCount()) === 0);

    /* Undo gives it back and nothing is deleted */
    reset(); shown.length = 0; gone = []; back = 0;
    el('l1').classList.remove(mod.HIDDEN_CLASS);
    acct.deferAccountDelete(app, { label: 'set list "B"', elements: el('l1'), commit: () => { gone.push('B'); return true; }, restore: () => { back++; } }, deps);
    shown[0].action.onAction();
    await advance(60000);
    ok('Undo shows the row again, deletes nothing, and the count goes back to 0', !el('l1').classList.contains(mod.HIDDEN_CLASS) && back === 1 && gone.length === 0 && acct.pendingUndoCount() === 0);

    /* keyboard: Control-Z undoes the latest waiting delete, but never while typing */
    reset(); shown.length = 0; gone = []; back = 0;
    acct.deferAccountDelete(app, { label: 'set list "C"', elements: el('l1'), commit: () => { gone.push('C'); return true; }, restore: () => { back++; } }, deps);
    el('typing').focus();
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true }));
    ok('Control-Z while typing in a field is left alone (it keeps its text-undo meaning)', back === 0 && acct.pendingUndoCount() === 1);
    el('typing').blur();
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true }));
    ok('Control-Z outside a field undoes the latest waiting delete', back === 1 && acct.pendingUndoCount() === 0);
    reset(); shown.length = 0;
    acct.deferAccountDelete(app, { label: 'set list "D"', elements: el('l1'), commit: () => true, restore: () => { back++; } }, deps);
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'z', metaKey: true, bubbles: true }));
    ok('Command-Z (Mac) does the same', acct.pendingUndoCount() === 0);

    /* several deletes: each counts, undoAllPending gives them all back (used when signing out anyway) */
    reset(); shown.length = 0; gone = []; back = 0;
    acct.deferAccountDelete(app, { label: 'x', elements: el('l1'), commit: () => { gone.push(1); return true; }, restore: () => { back++; } }, deps);
    acct.deferAccountDelete(app, { label: 'y', elements: el('l2'), commit: () => { gone.push(2); return true; }, restore: () => { back++; } }, deps);
    ok('two waiting deletes count as two', (await waitingCount()) === 2);
    acct.undoAllPending();
    await advance(60000);
    ok('undoAllPending gives both back and nothing is deleted', back === 2 && gone.length === 0 && acct.pendingUndoCount() === 0);

    /* leaving the page carries the waiting delete out at once (nothing is lost) */
    reset(); shown.length = 0; gone = [];
    acct.deferAccountDelete(app, { label: 'z', elements: el('l1'), commit: () => { gone.push('z'); return true; } }, deps);
    window.dispatchEvent(new window.Event('pagehide'));
    await tick();
    ok('closing the page carries the delete out at once', gone.length === 1 && acct.pendingUndoCount() === 0);

    /* no toast available: the delete is carried out at once rather than hidden with no way back */
    reset(); gone = [];
    acct.deferAccountDelete({ showToast: () => null }, { label: 'q', elements: el('l1'), commit: () => { gone.push('q'); return true; } }, deps);
    await tick();
    ok('with no message to show, the delete is carried out at once and does not stay "waiting"', gone.length === 1 && acct.pendingUndoCount() === 0);
    window.document.querySelectorAll('.' + mod.HIDDEN_CLASS).forEach((n) => n.classList.remove(mod.HIDDEN_CLASS));

    /* the public toast carries the action as a real, keyboard-reachable button */
    const appSrc = stripBlockComments(src('js/app.js'));
    const toastFn = appSrc.slice(appSrc.indexOf('showToast(message'), appSrc.indexOf('trackPageView('));
    ok('app.showToast takes an action and builds a real <button> for it (Tab and Enter reach it)',
        /showToast\(message, type = 'info', duration = 3000, action = null\)/.test(toastFn) && /createElement\('button'\)/.test(toastFn) && /actionBtn\.type = 'button'/.test(toastFn));
    ok('the action button label is set as text, never as HTML', /actionBtn\.textContent = String\(action\.actionLabel\)/.test(toastFn) && !/innerHTML[^;]*actionLabel/.test(toastFn));
    ok('pressing it runs the action and then closes the toast', /action\.onAction\(\)[\s\S]{0,60}toast\.hide\(\)/.test(toastFn));
    ok('showToast hands back a handle so Undo can close the message', /return \{ hide:/.test(toastFn));
    const guardSrc = stripBlockComments(src('js/modules/sign-out-guard.js'));
    ok('sign-out counts waiting deletes (undoWaiting is part of the total)', /parts\.undoWaiting = /.test(guardSrc) && /parts\.setAside \+ parts\.undoWaiting/.test(guardSrc));
    const ua = stripBlockComments(src('js/modules/user-auth.js'));
    ok('"Sign out anyway" gives waiting deletes back before the device is cleared', /confirmSignOut\(this\.app, \{ uid \}\)\) !== 'go'\) return \{ signedOut: false \};\s*[\s\S]{0,400}undoAllPending\(\)/.test(ua));
}

if (failed) { console.log(`\n${failed} check(s) failed.`); process.exit(1); }
console.log('\nAll undo-delete checks passed.');
