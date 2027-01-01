/**
 * iHymns — unsaved-changes tracker core (#2288)
 * =============================================
 * Drives the REAL js/modules/unsaved-changes.js under jsdom with a Bootstrap
 * stand-in for the shared Save/Discard/Stay dialog.
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. snapshot ignoring checkboxes (FormData filter)            -> "checkbox change is dirty" red
 *   2. beforeunload not checking anyDirty()                      -> "beforeunload only while dirty" red
 *   3. dropping the second-submit refusal in the submit handler  -> "double submit blocked" red
 *   4. dropping the hidden submitter copy                        -> "submitter value kept" red
 *   5. removing the pageshow unlock                              -> "pageshow unlocks" red
 *   6. renderSaveStatus writing every time                       -> "label writes only on change" red
 *   7. Ctrl+S ignoring the form that holds focus                 -> "Ctrl+S picks the focused form" red
 *
 * Usage: node tests/test-unsaved-changes-core.js
 */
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
const tick = () => new Promise((r) => setTimeout(r, 0));

const dom = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/manage/tunes', pretendToBeVisual: true });
const { window } = dom;
for (const k of ['window', 'document', 'Event', 'Element', 'HTMLElement', 'HTMLFormElement', 'FormData', 'File']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}
window.bootstrap = { Modal: function (el) { this.show = () => el.dispatchEvent(new window.Event('shown.bs.modal')); this.hide = () => el.dispatchEvent(new window.Event('hidden.bs.modal')); this.dispose = () => {}; } };

const U = await import(pathToFileURL(path.join(JS, 'modules', 'unsaved-changes.js')).href);
const doc = window.document;
const dlgBtn = (id) => doc.querySelector(`.modal button[data-choice="${id}"]`);
const setBody = (html) => { U._resetUnsaved(); doc.body.innerHTML = html; };

/* ---- dirty detection ---- */
setBody(`<form id="f" method="post"><input name="title" value="A"><input type="checkbox" name="on">
  <select name="m" multiple><option value="a">a</option><option value="b">b</option></select>
  <input name="csrf_token" value="t1"><input type="file" name="up"><div id="rows"></div><button type="submit" name="act" value="save">Save</button></form>`);
const f = doc.getElementById('f');
const src = U.trackForm(f);
ok('a fresh form is clean', src.isDirty() === false);
f.querySelector('[name=title]').value = 'B';
ok('a text change is dirty', src.isDirty() === true);
f.querySelector('[name=title]').value = 'A';
ok('changing back is clean again', src.isDirty() === false);
f.querySelector('[name=on]').checked = true;
ok('checkbox change is dirty', src.isDirty() === true);
f.querySelector('[name=on]').checked = false;
f.querySelector('option[value=b]').selected = true;
ok('multi-select change is dirty', src.isDirty() === true);
f.querySelector('option[value=b]').selected = false;
const row = doc.createElement('input'); row.name = 'extra[]'; row.value = 'x'; f.querySelector('#rows').appendChild(row);
ok('an added dynamic row is dirty', src.isDirty() === true);
row.remove();
ok('removing it is clean again', src.isDirty() === false);
f.querySelector('[name=csrf_token]').value = 'rotated';
ok('a rotated CSRF token is not a change', src.isDirty() === false);
console.log('  ⚪ file-input case NOT RUN (jsdom cannot attach a file to an input)');
f.querySelector('[name=title]').value = 'JS-filled';
U.rebaseline(f);
ok('rebaseline accepts JS-filled values as the new clean state', src.isDirty() === false);
src.discard();

/* ---- a field called "id" (#2570) ----
 * In a browser `form.id` is then that FIELD, not the id attribute. jsdom does not do this, so say it here. */
setBody('<form data-unsaved method="post"><input type="hidden" name="id" value="5"><input name="title" value="A"></form>'
    + '<form data-unsaved method="post"><input name="title" value="B"></form>');
for (const form of doc.querySelectorAll('form')) {
    const field = form.querySelector('[name=id]');
    if (field) Object.defineProperty(form, 'id', { get: () => field });
}
let threw = '';
let disarmShadow = () => {};
try { disarmShadow = U.armDocument(doc, window, { storage: null }); } catch (e) { threw = e.message; }
ok('a form with a field called "id" is armed without an error', threw === '', threw);
doc.querySelector('form [name=title]').value = 'changed';
ok('and its changes are noticed', U.anyDirty() === true);
disarmShadow();

/* ---- beforeunload ---- */
setBody('<form id="f" data-unsaved method="post"><input name="title" value="A"><button type="submit" name="act" value="save">Save</button></form>');
const disarm = U.armDocument(doc, window, { storage: null });
const f1 = doc.getElementById('f');
const bu = () => { const e = new window.Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };
ok('armDocument arms form[data-unsaved]', U.anyDirty() === false);
ok('beforeunload only while dirty: clean = no warning', bu() === false);
f1.querySelector('[name=title]').value = 'B';
ok('beforeunload only while dirty: dirty = warning', bu() === true);

/* ---- submit lock ---- */
let submitted = 0;
/* a window listener runs AFTER the document's, like the browser's own default action: it counts real submits */
window.addEventListener('submit', (e) => { if (!e.defaultPrevented) submitted++; e.preventDefault(); });
const btn = f1.querySelector('button');
btn.click();
ok('submit locks the buttons and shows "Saving…"', btn.disabled === true && btn.textContent === 'Saving…');
const hid = f1.querySelector('input[data-save-lock]');
ok('submitter name and value kept in a hidden copy', !!hid && hid.name === 'act' && hid.value === 'save');
f1.requestSubmit();
ok('double submit blocked', submitted === 1, String(submitted));
ok('beforeunload is quiet during the page\'s own submit', bu() === false);
window.dispatchEvent(Object.assign(new window.Event('pageshow'), { persisted: true }));
ok('pageshow unlocks (back/forward cache)', btn.disabled === false && btn.textContent === 'Save' && !f1.querySelector('input[data-save-lock]'));

/* ---- a form handler that cancels the submit leaves the form usable (review S2) ---- */
setBody('<form id="g" data-unsaved method="post"><input name="title" value="A"><button type="submit">Go</button></form>');
U.armDocument(doc, window, { storage: null });
const g = doc.getElementById('g');
g.addEventListener('submit', (e) => e.preventDefault());   // the page saves by script
g.querySelector('[name=title]').value = 'B';
g.querySelector('button').click();
ok('a handler that cancels the submit: buttons stay enabled, no "Saving…"', g.querySelector('button').disabled === false && g.querySelector('button').textContent === 'Go');
ok('a handler that cancels the submit: the leave warning stays on', bu() === true);

/* a download keeps the page on screen: the lock is released on a timer (review S2) */
setBody('<form id="d" data-unsaved method="post"><input name="q" value="a"><button type="submit" name="export" value="csv">CSV</button></form>');
U.armDocument(doc, window, { storage: null, lockReleaseMs: 30 });
const d = doc.getElementById('d');
d.querySelector('button').click();
ok('a real submit locks', d.querySelector('button').disabled === true);
await new Promise((r) => setTimeout(r, 80));
ok('a form still on screen after the release time is unlocked (file download)', d.querySelector('button').disabled === false && d.querySelector('button').textContent === 'CSV');
/* a form that opens in another tab is never locked */
setBody('<form id="t" data-unsaved method="post" target="_blank"><input name="q" value="a"><button type="submit">Go</button></form>');
U.armDocument(doc, window, { storage: null });
doc.getElementById('t').querySelector('button').click();
ok('target=_blank form is not locked', doc.getElementById('t').querySelector('button').disabled === false);

/* ---- several plain forms: Save is refused, one at a time (review S3) ---- */
setBody('<form id="p1" data-unsaved method="post"><input name="a" value="1"></form><form id="p2" data-unsaved method="post"><input name="b" value="1"></form><a id="lk" href="/manage/other">go</a>');
U.armDocument(doc, window, { storage: null });
doc.querySelector('[name=a]').value = '2'; doc.querySelector('[name=b]').value = '2';
let submits = 0;
window.addEventListener('submit', (e) => { submits++; e.preventDefault(); });
doc.getElementById('lk').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
await tick();
ok('two dirty plain forms: the dialog has no Save button', !dlgBtn('save') && !!dlgBtn('discard') && !!dlgBtn('stay'));
ok('the dialog says to save one card at a time and names both', /one card at a time/i.test(doc.querySelector('.modal').textContent) && /p1/.test(doc.querySelector('.modal').textContent) && /p2/.test(doc.querySelector('.modal').textContent));
dlgBtn('stay').click(); await tick(); await tick();
ok('nothing was submitted', submits === 0, String(submits));
const gg = U.guardAction(() => {}); await tick();
ok('guardAction offers no Save either', !dlgBtn('save'));
dlgBtn('stay').click(); await gg;
/* one plain form + one script-saved source: the script one saves first, the plain one last */
setBody('<form id="p1" data-unsaved method="post"><input name="a" value="1"></form>');
U.armDocument(doc, window, { storage: null });
doc.querySelector('[name=a]').value = '2';
const order = [];
U.registerSource({ id: 'ed', kind: 'editor', isDirty: () => true, save: async () => { order.push('editor'); return true; }, discard() {} });
window.addEventListener('submit', () => order.push('form'));
doc.getElementById('p1').addEventListener('submit', () => {});
const gz = U.guardAction(() => {}); await tick();
dlgBtn('save').click(); await gz; await tick();
ok('one plain form + a script source: the script saves first, the page-reloading form last', order.join() === 'editor,form', order.join());

/* ---- Save from a link prompt continues to the link after the reload (review, CONTINUE_KEY) ---- */
const cont = (note) => {
    setBody('<form id="c" data-unsaved method="post"><input name="a" value="1"></form>');
    window.sessionStorage.clear();
    if (note !== null) window.sessionStorage.setItem(U.CONTINUE_KEY, JSON.stringify(note));
    let to = null;
    const fake = { sessionStorage: window.sessionStorage, document: doc, location: { assign: (h) => { to = h; } } };
    U.resumeContinue(fake);
    return { to, left: window.sessionStorage.getItem(U.CONTINUE_KEY) };
};
let r1 = cont({ to: '/manage/other?x=1', at: Date.now() });
ok('a fresh same-site note is followed once and removed', r1.to === '/manage/other?x=1' && r1.left === null);
ok('an expired note is dropped, not followed', cont({ to: '/manage/other', at: Date.now() - U.CONTINUE_MAX_AGE_MS - 1000 }).to === null);
ok('another site or a protocol-relative path is never followed', cont({ to: 'https://evil.example/', at: Date.now() }).to === null && cont({ to: '//evil.example/', at: Date.now() }).to === null);
ok('no note, nothing happens', cont(null).to === null);
setBody('<div class="alert alert-danger">Could not save</div><form data-unsaved></form>');
window.sessionStorage.setItem(U.CONTINUE_KEY, JSON.stringify({ to: '/manage/other', at: Date.now() }));
let went = null; U.resumeContinue({ sessionStorage: window.sessionStorage, document: doc, location: { assign: (h) => { went = h; } } });
ok('a page that came back showing an error is not left', went === null);

/* ---- only an error box the person can SEE keeps them on the page ---- */
const followed = (html) => {
    setBody(html);
    window.sessionStorage.setItem(U.CONTINUE_KEY, JSON.stringify({ to: '/manage/other', at: Date.now() }));
    let to = null;
    U.resumeContinue({ sessionStorage: window.sessionStorage, document: doc, location: { assign: (h) => { to = h; } } });
    return to === '/manage/other';
};
ok('an error box marked hidden does not stop the navigation', followed('<div class="alert alert-danger" role="alert" hidden></div>'));
ok('a box inside a pop-up that is not open does not stop it', followed('<div class="modal fade"><div class="alert alert-warning" role="alert">x</div></div>'));
ok('a box with d-none does not stop it', followed('<div class="alert alert-danger d-none">x</div>'));
ok('a hidden box before a visible error: the visible one still stops it', !followed('<div role="alert" hidden></div><div class="alert alert-danger">x</div>'));
ok('an error in an OPEN pop-up stops it', !followed('<div class="modal show"><div class="alert alert-danger">x</div></div>'));
ok('a field marked invalid stops it', !followed('<input class="is-invalid">'));
/* A browser answers this itself (it also knows the style sheets). */
window.Element.prototype.checkVisibility = function () { return !this.classList.contains('css-hidden'); };
ok('the browser\'s own visibility answer is used when it has one', followed('<div class="alert alert-danger css-hidden">x</div>') && !followed('<div class="alert alert-danger">x</div>'));
delete window.Element.prototype.checkVisibility;

setBody('<form data-unsaved></form>');
window.sessionStorage.setItem(U.CONTINUE_KEY, JSON.stringify({ to: '/manage/x', at: 1 }));
U.armDocument(doc, window, { storage: null });
ok('armDocument reads (and so removes) the continue note on every page load', window.sessionStorage.getItem(U.CONTINUE_KEY) === null);

/* ---- status label ---- */
const lab = doc.createElement('span'); doc.body.appendChild(lab);
let writes = 0; const mo = new window.MutationObserver((r) => { writes += r.length; }); mo.observe(lab, { childList: true, characterData: true, subtree: true });
U.renderSaveStatus(lab, 'dirty'); await tick();
const w1 = writes;
U.renderSaveStatus(lab, 'dirty'); await tick();
ok('label text and role for each state', lab.textContent === 'Unsaved changes' && lab.getAttribute('role') === 'status');
ok('label writes only on change', writes === w1 && w1 > 0, `${writes} vs ${w1}`);
U.renderSaveStatus(lab, 'saving'); ok('saving label', lab.textContent === 'Saving…');
U.renderSaveStatus(lab, 'partial'); ok('partial label', lab.textContent === 'Some changes were not saved');
U.renderSaveStatus(lab, 'clean'); ok('clean label', lab.textContent === 'All changes saved');
U.renderSaveStatus(lab, 'saved', Date.UTC(2026, 11, 22, 14, 5));
ok('saved label always carries a zone', /^Saved .*\d{2}:\d{2}/.test(lab.textContent) && /[A-Z]{2,5}|GMT|UTC/.test(lab.textContent), lab.textContent);

/* ---- withSaveLock ---- */
const b2 = doc.createElement('button'); b2.textContent = 'Go'; doc.body.appendChild(b2);
let release; const pending = U.withSaveLock(b2, () => new Promise((r) => { release = r; }));
ok('withSaveLock disables while running', b2.disabled === true);
ok('withSaveLock refuses a second run', (await U.withSaveLock(b2, async () => true)) === false);
release(true); await pending;
ok('withSaveLock restores the button', b2.disabled === false && b2.textContent === 'Go');

/* ---- Ctrl/Cmd+S source choice ---- */
setBody('<form id="a"><input name="x" value="1"></form><form id="b"><input name="y" value="1"></form>');
U.armDocument(doc, window, { storage: null, toast: (m) => { toastMsg = m; } });
let toastMsg = ''; const saved = [];
const sa = U.registerSource({ id: 'A', kind: 'form', form: doc.getElementById('a'), isDirty: () => true, save: async () => { saved.push('A'); return true; }, discard() {} });
const sb = U.registerSource({ id: 'B', kind: 'form', form: doc.getElementById('b'), isDirty: () => true, save: async () => { saved.push('B'); return true; }, discard() {} });
const key = () => { const e = new window.KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true }); doc.dispatchEvent(e); return e.defaultPrevented; };
doc.querySelector('[name=y]').focus();
ok('Ctrl+S prevents the browser Save page', key() === true);
await tick();
ok('Ctrl+S picks the focused form', saved.join() === 'B', saved.join());
sa(); sb();
U.registerSource({ id: 'only', isDirty: () => true, save: async () => { saved.push('only'); return true; }, discard() {} });
doc.activeElement.blur?.(); key(); await tick();
ok('Ctrl+S falls back to the only dirty source', saved.includes('only'));
U._resetUnsaved(); U.armDocument(doc, window, { storage: null, toast: (m) => { toastMsg = m; } });
key();
ok('nothing to save: a toast says what to do', toastMsg === 'Press Save on the form you changed.', toastMsg);

/* ---- link guard and guardAction ---- */
setBody('<a id="l" href="/manage/other">go</a><a id="ext" href="https://example.org/">x</a><a id="hash" href="#top">h</a>');
U.armDocument(doc, window, { storage: null });
let discarded = 0, saves = 0, ran = 0;
U.registerSource({ id: 'e', kind: 'editor', isDirty: () => true, save: async () => { saves++; return true; }, discard: () => { discarded++; } });
const click = (id) => { const e = new window.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }); doc.getElementById(id).dispatchEvent(e); return e.defaultPrevented; };
ok('same-origin link while dirty is intercepted', click('l') === true);
await tick();
ok('the dialog offers Save, Discard and Stay', !!dlgBtn('save') && !!dlgBtn('discard') && !!dlgBtn('stay'));
dlgBtn('stay').click(); await tick(); await tick();
ok('Stay does nothing', saves === 0 && discarded === 0);
ok('external and #hash links are not intercepted', click('ext') === false && click('hash') === false);
const g1 = U.guardAction(() => { ran++; }); await tick();
dlgBtn('discard').click(); await g1;
ok('guardAction + Discard discards then runs', discarded === 1 && ran === 1);
const g2 = U.guardAction(() => { ran++; }); await tick();
dlgBtn('save').click(); await g2;
ok('guardAction + Save (AJAX source) saves then runs', saves === 1 && ran === 2);
const g3 = U.guardAction(() => { ran++; }); await tick();
dlgBtn('stay').click(); ok('guardAction + Stay does not run', (await g3) === false && ran === 2);
U._resetUnsaved();
ok('guardAction runs at once when clean', (await U.guardAction(() => { ran++; })) === true && ran === 3);

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
