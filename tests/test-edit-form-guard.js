/**
 * iHymn — edit drawer/modal guard (#2288, plan P5b)
 * ==================================================
 * Drives the REAL js/modules/edit-form-guard.js with the real unsaved-changes.js and local-draft.js under jsdom.
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. opened() not calling rebaseline        -> "filled form is clean after opened()" red
 *   2. draft key built without the record id  -> "drafts are re-keyed per record" red
 *   3. hide handler removed                   -> "closing a dirty form is held" red
 *   4. rebuildRows loop removed               -> "restore rebuilds rows" red
 *
 * Usage: node tests/test-edit-form-guard.js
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
const U = await import(pathToFileURL(path.join(JS, 'modules', 'unsaved-changes.js')).href);
const G = await import(pathToFileURL(path.join(JS, 'modules', 'edit-form-guard.js')).href);
const doc = window.document;

doc.body.innerHTML = `<script id="ihymns-save-policy" type="application/json">{"userId":7}</script>
<div id="m"><form id="f" method="post" data-unsaved><input name="name" value=""><div id="rows"></div></form></div>`;
const form = doc.getElementById('f');
const surface = doc.getElementById('m');
let hidden = 0;
const FakeModal = function (el) { this.show = () => el.dispatchEvent(new window.Event('shown.bs.modal')); this.hide = () => el.dispatchEvent(new window.Event('hidden.bs.modal')); this.dispose = () => {}; };
FakeModal.getInstance = () => ({ hide: () => { hidden++; surface.dispatchEvent(new window.Event('hidden.bs.modal')); } });
window.bootstrap = { Modal: FakeModal };
U.armDocument(doc, window, { userId: 7, storage: window.localStorage });

const addRow = () => { const i = doc.createElement('input'); i.name = 'alias_names[]'; doc.getElementById('rows').appendChild(i); };
const guard = G.attachEditGuard(form, surface, { scope: 'tunes', kind: 'modal', rows: [{ name: 'alias_names[]', add: addRow }] });

/* fill like the page does, then open */
form.elements.name.value = 'Tune A';
ok('a filled form looks dirty before opened()', U.isFormDirty(form) === true);
guard.opened(5);
ok('filled form is clean after opened()', U.isFormDirty(form) === false);

/* typing makes it dirty, and the draft is kept under this record */
form.elements.name.value = 'Tune A edited';
addRow(); form.querySelector('[name="alias_names[]"]').value = 'Old name';
ok('typing makes it dirty', U.isFormDirty(form) === true);
form.dispatchEvent(new window.Event('input', { bubbles: true }));
await new Promise((r) => setTimeout(r, 1100));
const keys = () => { const o = []; for (let i = 0; i < window.localStorage.length; i++) { const k = window.localStorage.key(i); if (k.includes('tunes')) o.push(k); } return o; };
ok('a draft was kept for record 5', keys().some((k) => k.endsWith('5')), keys().join(','));
guard.opened(9);
ok('drafts are re-keyed per record: record 9 has none', !keys().some((k) => k.endsWith('9')));
ok('opening another record shows no restore banner from record 5', doc.querySelectorAll('[data-draft-banner]').length === 0);

/* reopen record 5: banner, restore rebuilds the alias row */
doc.getElementById('rows').innerHTML = '';
form.elements.name.value = 'Tune A';
guard.opened(5);
const banner = doc.querySelector('[data-draft-banner]');
ok('reopening record 5 offers its draft back', !!banner);
if (banner) banner.querySelector('button.btn-primary').click();
ok('restore puts the typed value back', form.elements.name.value === 'Tune A edited');
ok('restore rebuilds rows', doc.querySelectorAll('[name="alias_names[]"]').length === 1 && doc.querySelector('[name="alias_names[]"]').value === 'Old name');

/* closing while dirty is held and asks */
let prevented = false;
const ev = new window.Event('hide.bs.modal', { cancelable: true });
surface.addEventListener('hide.bs.modal', (e) => { prevented = e.defaultPrevented; });
surface.dispatchEvent(ev);
await tick();
ok('closing a dirty form is held', ev.defaultPrevented === true);
const stay = doc.querySelector('.modal button[data-choice="stay"]');
ok('the Save / Discard / Stay question appears', !!stay && !!doc.querySelector('.modal button[data-choice="discard"]'));
doc.querySelector('.modal button[data-choice="discard"]').click();
await tick(); await tick();
ok('Discard closes the pop-up', hidden === 1);
ok('after Discard the form is clean again', U.isFormDirty(form) === false);

/* a clean close is not held */
const ev2 = new window.Event('hide.bs.modal', { cancelable: true });
surface.dispatchEvent(ev2);
ok('closing a clean form is not held', ev2.defaultPrevented === false);

/* the module must not import the registry by path (a second copy would split it) */
const fs = await import('node:fs');
const src = fs.readFileSync(path.join(JS, 'modules', 'edit-form-guard.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
ok('edit-form-guard.js has no import statements', !/^\s*import\s/m.test(src));

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
