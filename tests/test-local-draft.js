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
tf.dispatchEvent(new window.Event('submit', { cancelable: true }));
/* #2395: Submit is not a confirmed save — the draft is kept and only marked "sent". */
ok('submitting the form keeps the draft (not yet a confirmed save)', M.readDraft(ts, 3, 'tunes', 'new') !== null);
ok('...and marks it as sent', typeof M.readDraft(ts, 3, 'tunes', 'new').sentAt === 'number');
/* The page comes back (reload after the POST). No success message, or an error: draft is offered back. */
const bodyNow = window.document.body;
const back1 = mkForm('<input name="title" value="A"><button type="submit">Save</button>');
const h2 = M.trackDraft(back1, 'tunes:new', { storage: ts, userId: 3, now: () => 9 });
const bar2 = h2.offer();
ok('after a page with no success message the draft is offered back', !!bar2 && M.readDraft(ts, 3, 'tunes', 'new') !== null);
ok('...and is no longer marked as sent', M.readDraft(ts, 3, 'tunes', 'new').sentAt === undefined);
bar2 && bar2.remove();
const errBox = window.document.createElement('div'); errBox.className = 'alert alert-danger'; errBox.textContent = 'Save failed'; bodyNow.appendChild(errBox);
back1.dispatchEvent(new window.Event('submit', { cancelable: true }));
const h3 = M.trackDraft(back1, 'tunes:new', { storage: ts, userId: 3, now: () => 10 });
const bar3 = h3.offer();
ok('a page showing an error keeps the draft and offers it', !!bar3 && M.readDraft(ts, 3, 'tunes', 'new') !== null);
bar3 && bar3.remove(); errBox.remove();
back1.dispatchEvent(new window.Event('submit', { cancelable: true }));
const okBox = window.document.createElement('div'); okBox.className = 'alert alert-success'; okBox.textContent = 'Saved'; bodyNow.appendChild(okBox);
const h4 = M.trackDraft(back1, 'tunes:new', { storage: ts, userId: 3, now: () => 11 });
const bar4 = h4.offer();
ok('a page showing a success message deletes the draft', bar4 === null && M.readDraft(ts, 3, 'tunes', 'new') === null);
okBox.remove();
ok('an explicit remove() (a confirmed AJAX save) deletes the draft', (() => { tf.querySelector('[name=title]').value = 'D'; h.flush(); h.remove(); return M.readDraft(ts, 3, 'tunes', 'new') === null; })());

/* wiring derived from the tree */
const owner = fs.readFileSync(path.join(JS, 'modules', 'account-data-owner.js'), 'utf8');
ok('sign-out sweep uses STORAGE_ADMIN_DRAFT_PREFIX from constants.js', /STORAGE_ADMIN_DRAFT_PREFIX/.test(owner) && /clearAdminDraftKeys\(storage\)/.test(owner));
const src = fs.readFileSync(path.join(JS, 'modules', 'local-draft.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
ok('the module never sends anything (no fetch / XMLHttpRequest / sendBeacon)', !/\b(fetch|XMLHttpRequest|sendBeacon)\b/.test(src));
ok('the module never uses innerHTML', !/innerHTML/.test(src));

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
