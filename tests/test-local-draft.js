/**
 * iHymns — local drafts of unsaved admin work (#2288)
 * ===================================================
 * Drives the REAL js/modules/local-draft.js under jsdom. The storage prefix is
 * read from constants.js, never typed here (rule #34), and the sign-out sweep
 * in account-data-owner.js is checked from its source.
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. dropping `password` from NEVER_TYPES                      -> "password never stored" red
 *   2. removing the user id from userPrefix()                    -> "scoped by user" / purge red
 *   3. purgeDrafts skipping the age check                        -> "expired purged" red
 *   4. enforceCap removed                                        -> "25 per user" red
 *   5. removing the secret-name pattern test                     -> "secret-looking name" red
 *   6. clearAdminDrafts loop emptied                             -> "clear all" red
 *
 * Usage: node tests/test-local-draft.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const JS = path.join(ROOT, 'appWeb', 'public_html', 'js');
let failed = 0;
const ok = (label, cond, detail = '') => {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
};

const dom = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/manage/musicians' });
const { window } = dom;
for (const k of ['window', 'document', 'Event', 'HTMLElement']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}

const C = await import(pathToFileURL(path.join(JS, 'constants.js')).href);
const M = await import(pathToFileURL(path.join(JS, 'modules', 'local-draft.js')).href);
const PFX = C.STORAGE_ADMIN_DRAFT_PREFIX;
const T = M.currentTabId(window);   /* this tab's id (re-check finding 12) */

function memStore(limitBytes = Infinity) {
    const m = new Map();
    return {
        m, get length() { return m.size; }, key: (i) => Array.from(m.keys())[i] ?? null,
        getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => { if (v.length > limitBytes) throw new Error('quota'); m.set(k, String(v)); },
        removeItem: (k) => { m.delete(k); },
    };
}
const blocked = { get length() { throw new Error('blocked'); }, key() { throw new Error('blocked'); }, getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() { throw new Error('blocked'); } };

const mkForm = (html) => { window.document.body.innerHTML = '<div><form id="f">' + html + '</form></div>'; return window.document.getElementById('f'); };

/* key shape */
ok('prefix comes from constants.js and starts with the admin-draft prefix', PFX === 'ihymns_admin_draft:');
ok('key shape is prefix + v1 + user + scope + record', M.draftKey(42, 'song', 'MP-1008') === PFX + 'v1:42:song:MP-1008');
ok('new-song key keeps its uuid after the scope', M.draftKey(42, 'song', 'new:abc') === PFX + 'v1:42:song:new:abc');

/* denylist */
const f = mkForm(`
  <input name="title" value="A">
  <input name="pw" type="password" value="x">
  <input name="avatar" type="file">
  <input name="hid" type="hidden" value="h">
  <input name="code" autocomplete="one-time-code" value="1">
  <input name="api_key" value="k">
  <input name="csrf_token" value="t">
  <input name="notes" value="n">
  <div data-draft="off"><input name="private" value="p"></div>`);
const names = M.snapshotForm(f).map((e) => e.key);
ok('title and notes are stored', names.includes('title') && names.includes('notes'));
ok('password never stored', !names.includes('pw'));
ok('file, hidden and one-time-code never stored', !names.includes('avatar') && !names.includes('hid') && !names.includes('code'));
ok('secret-looking name never stored (key, csrf)', !names.includes('api_key') && !names.includes('csrf_token'));
ok('anything under data-draft="off" never stored', !names.includes('private'));

/* write / read / remove, user scoping */
const st = memStore();
f.querySelector('[name=title]').value = 'B';
const bases = M.baseMap(M.snapshotForm(mkForm('<input name="title" value="A"><input name="notes" value="n">')));
const f2 = mkForm('<input name="title" value="B"><input name="notes" value="n">');
ok('write reports ok', M.writeDraft(st, 7, 'musicians', '117', { page: '/x', entries: M.snapshotForm(f2, bases) }) === 'ok');
const d = M.readDraft(st, 7, 'musicians', '117');
ok('only the changed field is kept, with its base', d.entries.length === 1 && d.entries[0].key === 'title' && d.entries[0].base === 'A' && d.entries[0].value === 'B');
ok('scoped by user: another user sees nothing', M.readDraft(st, 8, 'musicians', '117') === null);
ok('nothing changed removes the draft', M.writeDraft(st, 7, 'musicians', '117', { entries: M.snapshotForm(f2) }) === 'empty' && M.readDraft(st, 7, 'musicians', '117') === null);

/* purge */
const now = 1_000_000_000_000;
M.writeDraft(st, 7, 'a', '1', { entries: [{ key: 'k', base: '', value: 'v' }] }, now);
M.writeDraft(st, 7, 'a', '2', { entries: [{ key: 'k', base: '', value: 'v' }] }, now - M.DRAFT_MAX_AGE_MS - 1);
M.writeDraft(st, 9, 'a', '3', { entries: [{ key: 'k', base: '', value: 'v' }] }, now);
st.setItem(PFX + 'v1:7:a:junk', 'not json');
const removed = M.purgeDrafts(st, 7, now);
ok('expired purged', M.readDraft(st, 7, 'a', '2') === null);
ok("another user's draft purged (shared computer)", M.readDraft(st, 9, 'a', '3') === null);
ok('unreadable draft purged and the fresh one kept', !st.m.has(PFX + 'v1:7:a:junk') && M.readDraft(st, 7, 'a', '1') !== null && removed === 3, String(removed));

/* nobody identified (expired session on the sign-in page): nothing is deleted (#2288 review S1) */
const stX = memStore();
M.writeDraft(stX, 7, 'a', '1', { entries: [{ key: 'k', base: '', value: 'v' }] }, now);
M.writeDraft(stX, 9, 'a', '2', { entries: [{ key: 'k', base: '', value: 'v' }] }, now);
ok('purge with no user id deletes nothing (session expiry keeps drafts)', M.purgeDrafts(stX, 0, now) === 0 && M.readDraft(stX, 7, 'a', '1') !== null && M.readDraft(stX, 9, 'a', '2') !== null);
ok('purge with no user id also for null/undefined', M.purgeDrafts(stX, null, now) === 0 && M.purgeDrafts(stX, undefined, now) === 0);
ok('the explicit signed-out sweep still clears everything', M.clearAdminDrafts(stX) === 2 && M.listDrafts(stX, 7).length === 0);

/* size cap and 25 per user */
ok('a draft over 256 KB is refused', M.writeDraft(st, 7, 'big', '1', { entries: [{ key: 'k', base: '', value: 'x'.repeat(M.DRAFT_MAX_BYTES + 10) }] }) === 'toolarge');
const st2 = memStore();
for (let i = 0; i < 30; i++) M.writeDraft(st2, 5, 's', String(i), { entries: [{ key: 'k', base: '', value: 'v' }] }, 1000 + i);
const mine = M.listDrafts(st2, 5);
ok('25 per user, the oldest dropped', mine.length === 25 && !mine.some((x) => x.record === '0') && mine.some((x) => x.record === '29'), String(mine.length));

/* blocked / full storage */
ok('blocked storage: write returns "blocked", never throws', M.writeDraft(blocked, 1, 's', 'r', { entries: [{ key: 'k', base: '', value: 'v' }] }) === 'blocked');
ok('blocked storage: purge, list and clear never throw', (() => { try { M.purgeDrafts(blocked, 1); M.listDrafts(blocked, 1); M.clearAdminDrafts(blocked); return true; } catch (_e) { return false; } })());
ok('full storage: write returns "blocked"', M.writeDraft(memStore(10), 1, 's', 'r', { entries: [{ key: 'k', base: '', value: 'vvvvvvvvvvvvvvvvvv' }] }) === 'blocked');

/* clear all */
st2.setItem('ihymns_theme', 'dark');
ok('clear all removes every draft and nothing else', M.clearAdminDrafts(st2) === 25 && st2.m.size === 1 && st2.getItem('ihymns_theme') === 'dark');

/* conflicts and restore */
const rf = mkForm('<input name="title" value="Z"><input type="checkbox" name="on"><select name="m" multiple><option value="a">a</option><option value="b">b</option></select>');
const draft = { entries: [{ key: 'title', base: 'A', value: 'B' }, { key: 'on', base: false, value: true }, { key: 'm', base: [], value: ['b'] }] };
ok('conflicts name fields whose server value moved since the draft', M.conflictingKeys(draft, { title: 'Z', on: false, m: [] }).join() === 'title');
ok('restore applies text, checkbox and multi-select and returns the count', M.applyDraft(rf, draft) === 3 && rf.querySelector('[name=title]').value === 'B' && rf.querySelector('[name=on]').checked && rf.querySelector('option[value=b]').selected && !rf.querySelector('option[value=a]').selected);

/* trackDraft: debounce, write, delete on submit, banner */
const tf = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
const timers = []; const ts = memStore();
const h = M.trackDraft(tf, 'tunes:new', { storage: ts, userId: 3, setTimer: (fn, ms) => { timers.push([fn, ms]); return timers.length; }, clearTimer: () => {}, now: () => 5 });
tf.querySelector('[name=title]').value = 'B';
tf.querySelector('[name=title]').dispatchEvent(new window.Event('input', { bubbles: true }));
ok('writes 1 second after the last change, not before', timers.length === 1 && timers[0][1] === 1000 && M.readDraft(ts, 3, 'tunes', 'new') === null);
timers[0][0]();
ok('then the draft exists', M.readDraft(ts, 3, 'tunes', 'new') !== null);
const bar = h.offer();
ok('a Restore banner is offered and says so in text', !!bar && /unsaved changes/.test(bar.textContent) && bar.querySelectorAll('button').length === 2);
bar.querySelector('button.btn-outline-secondary').click();
ok('Delete removes the draft and the banner', M.readDraft(ts, 3, 'tunes', 'new') === null && !window.document.querySelector('[data-draft-banner]'));
tf.querySelector('[name=title]').value = 'C'; h.flush();
tf.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
/* #2395: Submit is not a confirmed save — the draft is kept and only marked "sent". */
ok('submitting the form keeps the draft (not yet a confirmed save)', M.readDraft(ts, 3, 'tunes', 'new') !== null);
ok('...and marks it as sent', typeof M.readDraft(ts, 3, 'tunes', 'new').sentAt === 'number');
/* The page comes back (reload after the POST). Settling happens ONCE, at that first page load (review S4),
   never later from whatever message happens to be on screen. */
const bodyNow = window.document.body;
const back1 = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
M.settleSentDrafts(ts, 3, window.document, T);
ok('a first page with no success message keeps the draft', M.readDraft(ts, 3, 'tunes', 'new') !== null);
ok('...and it is no longer marked as sent', M.readDraft(ts, 3, 'tunes', 'new').sentAt === undefined);
const h2 = M.trackDraft(back1, 'tunes:new', { storage: ts, userId: 3, now: () => 9 });
const bar2 = h2.offer();
ok('...and is offered back', !!bar2);
bar2 && bar2.remove();
const errBox = window.document.createElement('div'); errBox.className = 'alert alert-danger'; errBox.textContent = 'Save failed'; bodyNow.appendChild(errBox);
back1.querySelector('[name=title]').value = 'C';   /* the form holds exactly what the draft holds (R3-2) */
back1.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
M.settleSentDrafts(ts, 3, window.document, T);
const h3 = M.trackDraft(back1, 'tunes:new', { storage: ts, userId: 3, now: () => 10 });
const bar3 = h3.offer();
ok('a page showing an error keeps the draft and offers it', !!bar3 && M.readDraft(ts, 3, 'tunes', 'new') !== null);
bar3 && bar3.remove(); errBox.remove();
back1.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
const okBox = window.document.createElement('div'); okBox.className = 'alert alert-success'; okBox.textContent = 'Saved'; bodyNow.appendChild(okBox);
M.settleSentDrafts(ts, 3, window.document, T);
ok('a first page showing a success message deletes the draft', M.readDraft(ts, 3, 'tunes', 'new') === null);
okBox.remove();

/* Review S3: hidden error boxes that real pages carry must never count as a failed save. Derived from the tree. */
const MANAGE = path.join(ROOT, 'appWeb', 'public_html', 'manage');
const hiddenBoxes = [];
const visibleBoxes = [];
for (const f of fs.readdirSync(MANAGE).filter((n) => n.endsWith('.php'))) {
    const txt = fs.readFileSync(path.join(MANAGE, f), 'utf8');
    for (const m of txt.matchAll(/<div\b[^>]*class="[^"]*alert-danger[^"]*"[^>]*>/g)) {
        const tag = m[0].replace(/<\?[\s\S]*?\?>/g, '');
        (/\shidden\b|d-none|display\s*:\s*none/.test(tag) ? hiddenBoxes : visibleBoxes).push({ f, tag });
    }
}
ok('found hidden error boxes in the real pages to test against (derived from the tree)', hiddenBoxes.length >= 10, String(hiddenBoxes.length));
const docWith = (html) => new JSDOM('<!doctype html><body>' + html + '</body>', { url: 'http://localhost/manage/musicians' }).window.document;
let allIgnored = true; let firstBad = '';
for (const { f, tag } of hiddenBoxes) {
    const d = docWith(tag + '</div><div class="alert alert-success">Saved</div>');
    if (!M.saveConfirmed(d)) { allIgnored = false; firstBad = f + ' ' + tag; break; }
}
ok('a hidden error box (hidden / d-none / display:none) never turns a good save into a failure', allIgnored, firstBad);
ok('...but a VISIBLE error box still does', !M.saveConfirmed(docWith('<div class="alert alert-danger">No</div><div class="alert alert-success">Saved</div>')));
ok('an error box inside a modal is ignored', M.saveConfirmed(docWith('<div class="modal"><div class="alert alert-danger">x</div></div><div class="alert alert-success">Saved</div>')));
ok('an error box hidden by an inline display:none (itself or a parent) is ignored', M.saveConfirmed(docWith('<div style="display: none"><div class="alert alert-danger">x</div></div><div class="alert alert-danger" style="display:none">y</div><div class="alert alert-success">Saved</div>')));
ok('a wizard alert is ignored even if not hidden', M.saveConfirmed(docWith('<div data-wiz-alert class="alert alert-danger">x</div><div class="alert alert-success">Saved</div>')));
ok('the explicit marker counts without a success class', M.saveConfirmed(docWith('<p data-save-confirmed>Done</p>')));
ok('a marker for ANOTHER scope or record does not confirm this draft',
    !M.saveConfirmed(docWith('<p data-save-confirmed data-save-scope="tunes" data-save-record="5">Done</p>'), { scope: 'tunes', record: '9' })
    && !M.saveConfirmed(docWith('<p data-save-confirmed data-save-scope="works" data-save-record="9">Done</p>'), { scope: 'tunes', record: '9' })
    && M.saveConfirmed(docWith('<p data-save-confirmed data-save-scope="tunes" data-save-record="9">Done</p>'), { scope: 'tunes', record: '9' }));

/* Review S4, case 1: an edit pop-up saved fine. The draft is settled at the NEXT page load, so opening the same
   record later, with nothing on screen, offers nothing. */
const es = memStore();
const ef = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
const eh = M.trackDraft(ef, 'tunes:7', { storage: es, userId: 3, now: () => 20 });
ef.querySelector('[name=title]').value = 'typed'; eh.flush();
ef.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
M.settleSentDrafts(es, 3, docWith('<div class="alert alert-success">Saved</div>'), T);
ok('S4 case 1: after a good save the draft is gone at the first page load', M.readDraft(es, 3, 'tunes', '7') === null);
/* Case 2: refused save, then (at open time) an unrelated success message is on screen. */
const ef2 = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
const eh2 = M.trackDraft(ef2, 'tunes:8', { storage: es, userId: 3, now: () => 21 });
ef2.querySelector('[name=title]').value = 'precious typing'; eh2.flush();
ef2.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
M.settleSentDrafts(es, 3, docWith('<div class="alert alert-danger">The save was refused</div>'), T);
ok('S4 case 2: a refused save keeps the typing', M.readDraft(es, 3, 'tunes', '8') !== null && M.readDraft(es, 3, 'tunes', '8').sentAt === undefined);
const later = M.trackDraft(ef2, 'tunes:8', { storage: es, userId: 3, now: () => 22 });
window.document.body.insertAdjacentHTML('beforeend', '<div class="alert alert-success">Something else saved</div>');
ok('...and an unrelated success message at open time does NOT delete it; it is offered back', !!later.offer() && M.readDraft(es, 3, 'tunes', '8') !== null);
window.document.querySelector('.alert-success').remove();
/* A draft sent from ANOTHER page is never confirmed by this page's message. */
const ef3 = mkForm('<input name="title" value="A">');
const eh3 = M.trackDraft(ef3, 'tunes:9', { storage: es, userId: 3, now: () => 23 });
ef3.querySelector('[name=title]').value = 'x'; eh3.flush();
M.writeDraft(es, 3, 'tunes', '9', { page: '/manage/other', entries: M.snapshotForm(ef3, { title: 'A' }) });
{ const d = M.readDraft(es, 3, 'tunes', '9'); d.sentAt = 1; es.setItem(M.draftKey(3, 'tunes', '9'), JSON.stringify(d)); }
M.settleSentDrafts(es, 3, docWith('<div class="alert alert-success">Saved</div>'), T);
ok('a draft sent from a different page is kept, not settled by this page\'s message', M.readDraft(es, 3, 'tunes', '9') !== null);
ok('an explicit remove() (a confirmed AJAX save) deletes the draft', (() => { tf.querySelector('[name=title]').value = 'D'; h.flush(); h.remove(); return M.readDraft(ts, 3, 'tunes', 'new') === null; })());


/* Re-check finding 11: a submit that another handler cancelled (no request is sent) must NOT mark the draft sent. */
{
    const cs = memStore();
    const cf = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const ch = M.trackDraft(cf, 'tunes:c1', { storage: cs, userId: 3, now: () => 30 });
    cf.querySelector('[name=title]').value = 'typed'; ch.flush();
    cf.addEventListener('submit', (e) => e.preventDefault());   /* registered AFTER the draft's own listener */
    cf.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
    ok('F11: a cancelled submit (a handler registered later called preventDefault) does not mark the draft sent', M.readDraft(cs, 3, 'tunes', 'c1').sentAt === undefined);
    const cf2 = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const ch2 = M.trackDraft(cf2, 'tunes:c2', { storage: cs, userId: 3, now: () => 31 });
    cf2.querySelector('[name=title]').value = 'typed'; ch2.flush();
    cf2.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
    ok('F11: an ordinary submit still marks it sent', typeof M.readDraft(cs, 3, 'tunes', 'c2').sentAt === 'number');
    ch.stop(); ch2.stop();
}

/* Re-check finding 12: "sent" belongs to the tab that sent it; another tab's page load must not settle it. */
{
    const xs = memStore();
    const xf = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const xh = M.trackDraft(xf, 'tunes:t1', { storage: xs, userId: 3, now: () => 40 });
    xf.querySelector('[name=title]').value = 'typed'; xh.flush();
    xf.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
    const sent = M.readDraft(xs, 3, 'tunes', 't1');
    ok('F12: the sent mark records which tab sent it', typeof sent.sentTab === 'string' && sent.sentTab === T);
    const r = M.settleSentDrafts(xs, 3, docWith('<div class="alert alert-success">Saved</div>'), 'another-tab');
    ok('F12: another tab\'s page load neither deletes nor un-marks it', r.removed === 0 && r.kept === 0 && M.readDraft(xs, 3, 'tunes', 't1') !== null && typeof M.readDraft(xs, 3, 'tunes', 't1').sentAt === 'number');
    const r2 = M.settleSentDrafts(xs, 3, docWith('<div class="alert alert-success">Saved</div>'), T);
    ok('F12: the sending tab settles it', r2.removed === 1 && M.readDraft(xs, 3, 'tunes', 't1') === null);
    ok('F12: with no tab id nothing is ever deleted', (() => {
        const ys = memStore(); M.writeDraft(ys, 3, 'tunes', 'u', { page: '', entries: [{ key: 'a', base: 'x', value: 'y' }] }, 1);
        const d = M.readDraft(ys, 3, 'tunes', 'u'); d.sentAt = 1; d.sentTab = ''; ys.setItem(M.draftKey(3, 'tunes', 'u'), JSON.stringify(d));
        M.settleSentDrafts(ys, 3, docWith('<div class="alert alert-success">Saved</div>'), '');
        return M.readDraft(ys, 3, 'tunes', 'u') !== null;
    })());
}

/* Re-check finding 14: only a draft MARKED sent is ever settled; a typed-but-never-sent draft survives any success message. */
{
    const ns = memStore();
    const nf = mkForm('<input name="title" value="A">');
    const nh = M.trackDraft(nf, 'tunes:n1', { storage: ns, userId: 3, now: () => 50 });
    nf.querySelector('[name=title]').value = 'precious'; nh.flush();
    const r = M.settleSentDrafts(ns, 3, docWith('<div class="alert alert-success">Saved</div>'), T);
    ok('F14: a draft that was never sent is not touched by a success message', r.removed === 0 && M.readDraft(ns, 3, 'tunes', 'n1') !== null);
    { const d = M.readDraft(ns, 3, 'tunes', 'n1'); d.sentTab = T; ns.setItem(M.draftKey(3, 'tunes', 'n1'), JSON.stringify(d)); }
    const r3 = M.settleSentDrafts(ns, 3, docWith('<div class="alert alert-success">Saved</div>'), T);
    ok('F14: even carrying this tab\'s id, a draft with no sent mark is never settled', r3.removed === 0 && M.readDraft(ns, 3, 'tunes', 'n1') !== null);
}

/* wiring derived from the tree (review S4): settling happens once at page load, never inside offer() */
{
    const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    const ld = strip(fs.readFileSync(path.join(JS, 'modules', 'local-draft.js'), 'utf8'));
    const um = strip(fs.readFileSync(path.join(JS, 'modules', 'unsaved-changes.js'), 'utf8'));
    const offerBody = ld.slice(ld.indexOf('const offer = () =>'), ld.indexOf('const stop = () =>'));
    ok('offer() never settles a draft from whatever message is on screen', offerBody.length > 50 && !/sentAt|saveConfirmed/.test(offerBody));
    ok('the page-load arming settles sent drafts once, before offering any', /settleSentDrafts\(st, userId, doc, currentTabId\(win\)\)/.test(um) && um.indexOf('settleSentDrafts(st') < um.indexOf('trackDraft(f'));
}

/* Review round 3, items 2-4: a "sent" mark is only for a draft that IS what was just submitted, and belongs to one
   live submit in one tab. */
{
    const submit = (f) => f.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
    /* item 2a: an old draft the person ignored (banner left up) and a form whose current values differ */
    const as = memStore();
    M.writeDraft(as, 3, 'tunes', 'r1', { page: '', entries: [{ key: 'title', base: 'A', value: 'old typing' }] }, 1);
    const af = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const ah = M.trackDraft(af, 'tunes:r1', { storage: as, userId: 3, now: () => 50 });
    af.querySelector('[name=title]').value = 'something else';
    af.querySelector('[name=title]').dispatchEvent(new window.Event('input', { bubbles: true }));   /* arms the timer; submit flushes it */
    submit(af);
    ok('R3-2: the draft is marked sent when the form itself was flushed into it', typeof M.readDraft(as, 3, 'tunes', 'r1').sentAt === 'number');
    ah.stop();
    /* item 2a proper: old draft, form unchanged since (the person ignored the banner), then saves */
    const bs = memStore();
    M.writeDraft(bs, 3, 'tunes', 'r2', { page: '', entries: [{ key: 'title', base: 'A', value: 'old typing' }] }, 1);
    const bf = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const bh = M.trackDraft(bf, 'tunes:r2', { storage: bs, userId: 3, now: () => 51 });
    submit(bf);
    ok('R3-2: an old draft the person ignored is NOT marked sent by an unrelated save', M.readDraft(bs, 3, 'tunes', 'r2').sentAt === undefined);
    bh.stop();
    /* item 2b: a file-only save (nothing typed, a draft from earlier) */
    const cs = memStore();
    M.writeDraft(cs, 3, 'tunes', 'r3', { page: '', entries: [{ key: 'title', base: 'A', value: 'earlier typing' }] }, 1);
    const cf = mkForm('<input name="title" value="A"><input type="file" name="photo"><button type="submit">Save</button>');
    const ch = M.trackDraft(cf, 'tunes:r3', { storage: cs, userId: 3, now: () => 52 });
    submit(cf);
    ok('R3-2: a file-only save does not mark an earlier draft sent', M.readDraft(cs, 3, 'tunes', 'r3').sentAt === undefined);
    ch.stop();
    /* item 2c: tab B has typing that tab A did not see */
    const ds = memStore();
    const df = mkForm('<input name="title" value="A"><input name="note" value=""><button type="submit">Save</button>');
    const dh = M.trackDraft(df, 'tunes:r4', { storage: ds, userId: 3, now: () => 53 });
    df.querySelector('[name=title]').value = 'tabA'; dh.flush();
    M.writeDraft(ds, 3, 'tunes', 'r4', { page: '', entries: [{ key: 'title', base: 'A', value: 'tabA' }, { key: 'note', base: '', value: 'tab B unsent typing' }] }, 60);
    submit(df);
    ok('R3-2: tab B\'s unsent typing keeps the draft from being marked sent by tab A', M.readDraft(ds, 3, 'tunes', 'r4').sentAt === undefined);
    dh.stop();
    /* item 3: another form submits in the same tab -> our own mark goes */
    const es = memStore();
    const ef = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const eh = M.trackDraft(ef, 'tunes:r5', { storage: es, userId: 3, now: () => 54 });
    ef.querySelector('[name=title]').value = 'x'; eh.flush(); submit(ef);
    ok('R3-3: marked sent first', typeof M.readDraft(es, 3, 'tunes', 'r5').sentAt === 'number');
    window.document.body.insertAdjacentHTML('beforeend', '<form id="other"><button type="submit">Go</button></form>');
    submit(window.document.getElementById('other'));
    ok('R3-3: submitting a DIFFERENT form clears the earlier sent mark', M.readDraft(es, 3, 'tunes', 'r5').sentAt === undefined);
    /* item 3: pageshow from the back/forward cache */
    ef.querySelector('[name=title]').value = 'y'; eh.flush(); submit(ef);
    ok('R3-3: marked sent again', typeof M.readDraft(es, 3, 'tunes', 'r5').sentAt === 'number');
    const ps = new window.Event('pageshow'); Object.defineProperty(ps, 'persisted', { value: true });
    window.dispatchEvent(ps);
    ok('R3-3: a page restored from the back/forward cache clears this tab\'s sent marks', M.readDraft(es, 3, 'tunes', 'r5').sentAt === undefined);
    eh.stop();
    /* item 4: a tab opened from another gets its own id */
    const w1 = new JSDOM('<!doctype html>', { url: 'http://localhost/manage/', runScripts: 'outside-only' }).window;
    const idFirst = M.currentTabId(w1);
    Object.defineProperty(w1, 'opener', { value: {}, configurable: true });
    w1.name = '';
    const copied = new JSDOM('<!doctype html>', { url: 'http://localhost/manage/' }).window;
    copied.sessionStorage.setItem('ihymns_tab_id', idFirst);   /* what a browser copies into an opened tab */
    Object.defineProperty(copied, 'opener', { value: {}, configurable: true });
    const idCopied = M.currentTabId(copied);
    ok('R3-4: a tab opened from another does not share its tab id', idCopied !== idFirst && idCopied !== '');
    ok('R3-4: ...and keeps its own id on the next page load', M.currentTabId(copied) === idCopied);
}

/* #2408 items 6-9: merge an ignored draft, settle against what is really sent, tab id fixes. */
{
    const submit = (f) => f.dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));
    const typed = (el, v) => { el.value = v; el.dispatchEvent(new window.Event('input', { bubbles: true })); };
    /* item 6: an older draft the person ignored must survive typing in a DIFFERENT field */
    const s6 = memStore();
    M.writeDraft(s6, 3, 'tunes', 'm1', { page: '', entries: [{ key: 'title', base: 'A', value: 'old typing' }] }, 1);
    const f6 = mkForm('<input name="title" value="A"><input name="note" value=""><button type="submit">Save</button>');
    const h6 = M.trackDraft(f6, 'tunes:m1', { storage: s6, userId: 3, now: () => 60 });
    typed(f6.querySelector('[name=note]'), 'new note'); h6.flush();
    const d6 = M.readDraft(s6, 3, 'tunes', 'm1');
    ok('#2408-6: typing in another field keeps the ignored draft\'s other entry', d6.entries.some((e) => e.key === 'title' && e.value === 'old typing') && d6.entries.some((e) => e.key === 'note' && e.value === 'new note'));
    typed(f6.querySelector('[name=note]'), ''); h6.flush();
    const d6b = M.readDraft(s6, 3, 'tunes', 'm1');
    ok('#2408-6: a field typed in and then put back is dropped, not resurrected', d6b.entries.length === 1 && d6b.entries[0].key === 'title');
    h6.stop();
    /* item 7: a removed row and a handler that tidies a value */
    const s7 = memStore();
    const f7 = mkForm('<input name="title" value="A"><input name="row" value=""><input name="row" value=""><button type="submit">Save</button>');
    const h7 = M.trackDraft(f7, 'tunes:m2', { storage: s7, userId: 3, now: () => 61 });
    typed(f7.querySelector('[name=title]'), 'T');
    typed(f7.querySelectorAll('[name=row]')[1], 'gone'); h7.flush();
    f7.querySelectorAll('[name=row]')[1].remove();   /* removed with no change event */
    submit(f7);
    const d7 = M.readDraft(s7, 3, 'tunes', 'm2');
    ok('#2408-7: a row removed before Save does not stop the draft being marked sent', d7 && typeof d7.sentAt === 'number' && d7.entries.every((e) => e.key !== 'row#2'));
    h7.stop();
    const s7b = memStore();
    const f7b = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
    const h7b = M.trackDraft(f7b, 'tunes:m3', { storage: s7b, userId: 3, now: () => 62 });
    typed(f7b.querySelector('[name=title]'), 'typed'); h7b.flush();
    f7b.addEventListener('submit', () => { f7b.querySelector('[name=title]').value = 'tidied'; });
    submit(f7b);
    const d7b = M.readDraft(s7b, 3, 'tunes', 'm3');
    ok('#2408-7: a submit handler that tidies a value is still settled (the draft is re-written at submit)', d7b && typeof d7b.sentAt === 'number' && d7b.entries[0].value === 'tidied');
    h7b.stop();
    /* item 8: a field disabled at submit is not sent, so its draft must stay */
    const s8 = memStore();
    const f8 = mkForm('<input name="title" value="A"><input name="note" value=""><button type="submit">Save</button>');
    const h8 = M.trackDraft(f8, 'tunes:m4', { storage: s8, userId: 3, now: () => 63 });
    typed(f8.querySelector('[name=title]'), 'T'); typed(f8.querySelector('[name=note]'), 'N'); h8.flush();
    f8.querySelector('[name=note]').disabled = true;
    submit(f8);
    ok('#2408-8: a field disabled at submit keeps the draft (not marked sent)', M.readDraft(s8, 3, 'tunes', 'm4').sentAt === undefined);
    h8.stop();
    /* item 9: tab id */
    const wn = new JSDOM('<!doctype html>', { url: 'http://localhost/manage/' }).window;
    wn.name = 'someone-elses-name';
    const idn = M.currentTabId(wn);
    ok('#2408-9: an existing window name is never overwritten', wn.name === 'someone-elses-name' && idn !== '');
    ok('#2408-9: ...and the id is steady within that window', M.currentTabId(wn) === idn);
    const wc = new JSDOM('<!doctype html>', { url: 'http://localhost/manage/' }).window;
    const idc = M.currentTabId(wc);
    wc.history.pushState({}, '', '/manage/two');
    wc.name = '';   /* a browser cleared the name between pages */
    ok('#2408-9: a cleared window name in a tab that has been navigating keeps its id', M.currentTabId(wc) === idc);
    const srcNoComments = fs.readFileSync(path.join(JS, 'modules', 'local-draft.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    ok('#2408-9: the dead opener test is gone', !/w\.opener/.test(srcNoComments));
}

/* wiring derived from the tree */
const owner = fs.readFileSync(path.join(JS, 'modules', 'account-data-owner.js'), 'utf8');
ok('sign-out sweep uses STORAGE_ADMIN_DRAFT_PREFIX from constants.js', /STORAGE_ADMIN_DRAFT_PREFIX/.test(owner) && /clearAdminDraftKeys\(storage\)/.test(owner));
const src = fs.readFileSync(path.join(JS, 'modules', 'local-draft.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
ok('the module never sends anything (no fetch / XMLHttpRequest / sendBeacon)', !/\b(fetch|XMLHttpRequest|sendBeacon)\b/.test(src));
ok('the module never uses innerHTML', !/innerHTML/.test(src));

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
