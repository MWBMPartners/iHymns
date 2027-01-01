/**
 * iHymns — shared confirm and Save/Discard/Stay dialogs (#2288, #2289)
 * ====================================================================
 * Drives the REAL js/utils/confirm-dialog.js under jsdom with a small
 * Bootstrap stand-in, and derives the wiring from the tree (rule #34).
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. body written with innerHTML instead of textContent      -> "markup is not injected" red
 *   2. Escape/dismiss resolving to the confirm id               -> "dismiss = cancel / stay" red
 *   3. removing the one-shot bypass flag in the form handler    -> "re-submits once" red (loops)
 *   4. falling back to window.confirm even when Bootstrap exists-> "fallback only without Bootstrap" red
 *   5. dropping `window.iHymnsConfirm =` from admin-footer.php  -> footer wiring red
 *   6. (P13c) removing the body `white-space: pre-line` line     -> "line breaks kept" red
 *
 * Usage: node tests/test-confirm-dialog.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const MODULE = path.join(PUB, 'js', 'utils', 'confirm-dialog.js');

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
}
const tick = () => new Promise((r) => setTimeout(r, 0));

const dom = new JSDOM('<!doctype html><body><button id="trigger">t</button></body>', { url: 'http://localhost/' });
const { window } = dom;
for (const k of ['window', 'document', 'Element', 'HTMLFormElement', 'HTMLElement']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}

/* Bootstrap stand-in: show() fires 'shown', hide() fires 'hidden'. */
let nativeConfirmCalls = 0;
let nativeConfirmAnswer = true;
window.confirm = () => { nativeConfirmCalls++; return nativeConfirmAnswer; };
function installBootstrap() {
    window.bootstrap = {
        Modal: function (el) {
            this.show = () => { el.dispatchEvent(new window.Event('shown.bs.modal')); };
            this.hide = () => { el.dispatchEvent(new window.Event('hidden.bs.modal')); };
            this.dispose = () => {};
        },
    };
}
installBootstrap();

const mod = await import(pathToFileURL(MODULE).href);
const dlg = () => window.document.querySelector('.modal');
const btn = (id) => dlg().querySelector(`button[data-choice="${id}"]`);

/* ---- confirmDialog ---- */
window.document.getElementById('trigger').focus();
let p = mod.confirmDialog({ title: 'T <b>x</b>', body: 'Delete <img src=x onerror=alert(1)> now?', confirmLabel: 'Remove' });
ok('dialog is an accessible alertdialog', dlg().getAttribute('role') === 'alertdialog' && !!dlg().getAttribute('aria-labelledby'));
ok('markup is not injected (title and body are text)', dlg().querySelector('img') === null && dlg().querySelector('.modal-title b') === null);
ok('safe (Cancel) button has focus first', window.document.activeElement === btn('cancel'));
ok('confirm button carries the given label and is danger', btn('confirm').textContent === 'Remove' && btn('confirm').classList.contains('btn-danger'));
btn('confirm').click();
ok('confirm resolves true', (await p) === true);
ok('dialog removed from the page afterwards', dlg() === null);
ok('focus returned to the trigger', window.document.activeElement === window.document.getElementById('trigger'));

p = mod.confirmDialog({ body: 'x' }); btn('cancel').click();
ok('cancel resolves false', (await p) === false);

p = mod.confirmDialog({ body: 'x' });
dlg().dispatchEvent(new window.Event('hidden.bs.modal'));   // Escape / backdrop path
ok('dismiss (Escape/backdrop) resolves false', (await p) === false);

p = mod.confirmDialog({ body: 'x', danger: false, confirmLabel: 'Go' });
ok('danger:false uses the primary colour', btn('confirm').classList.contains('btn-primary'));
btn('cancel').click(); await p;

/* ---- multi-line body keeps its line breaks (P13c) ---- */
p = mod.confirmDialog({ body: 'Line one\n\nLine two' });
const mBody = dlg().querySelector('.modal-body');
ok('multi-line body keeps its line breaks (white-space: pre-line)', mBody.style.whiteSpace === 'pre-line' && mBody.textContent === 'Line one\n\nLine two');
btn('cancel').click(); await p;

/* ---- chooseDialog ---- */
const choices = [{ id: 'save', label: 'Save', primary: true }, { id: 'discard', label: 'Discard', danger: true }, { id: 'stay', label: 'Stay' }];
p = mod.chooseDialog({ title: 'Unsaved', body: 'b', choices });
ok('Stay has focus first', window.document.activeElement === btn('stay'));
btn('save').click();
ok('chooseDialog resolves the pressed id', (await p) === 'save');
p = mod.chooseDialog({ body: 'b', choices }); btn('discard').click();
ok('discard id resolves', (await p) === 'discard');
p = mod.chooseDialog({ body: 'b', choices }); dlg().dispatchEvent(new window.Event('hidden.bs.modal'));
ok('dismiss resolves "stay"', (await p) === 'stay');

/* ---- asked from inside another pop-up (#2570) ---- */
window.document.body.insertAdjacentHTML('beforeend', '<div class="modal show" id="under" tabindex="-1"><button id="inner">x</button></div>');
const under = window.document.getElementById('under');
const trap = [];
window.bootstrap.Modal.getInstance = (el) => (el === under
    ? { _focustrap: { deactivate: () => trap.push('off'), activate: () => { trap.push('on'); under.focus(); } } } : null);
window.document.getElementById('inner').focus();
p = mod.confirmDialog({ body: 'x' });
const asked = [...window.document.querySelectorAll('.modal')].pop();
window.document.body.classList.remove('modal-open');   // what Bootstrap does as ours closes
asked.querySelector('button[data-choice="cancel"]').click(); await p;
ok('the pop-up underneath holds focus again', trap.join(',') === 'off,on', trap.join(','));
ok('and focus is back on the button that asked', window.document.activeElement === window.document.getElementById('inner'));
ok('and the page behind stays still (modal-open)', window.document.body.classList.contains('modal-open'));
under.remove();
window.document.body.classList.remove('modal-open');
window.document.body.style.overflow = '';

/* ---- delegation ---- */
const off = mod.installConfirmDelegation(window.document);
window.document.body.insertAdjacentHTML('beforeend',
    '<form id="f" data-confirm="Delete it?" method="post" action="#"><input name="a" value="1"><button id="del" name="act" value="del">Del</button></form>');
const form = window.document.getElementById('f');
let submits = 0;
form.addEventListener('submit', (e) => { e.preventDefault(); submits++; lastSubmitter = e.submitter; });
let lastSubmitter = null;
window.HTMLFormElement.prototype.requestSubmit = function (s) {
    const ev = new window.Event('submit', { cancelable: true, bubbles: true }); ev.submitter = s || null; this.dispatchEvent(ev);
};
window.document.getElementById('del').click();
await tick();
ok('submit is held back while the question is open', submits === 0 && !!dlg());
btn('cancel').click(); await tick();
ok('cancel: form not submitted', submits === 0);
window.document.getElementById('del').click(); await tick();
btn('confirm').click(); await tick(); await tick();
ok('OK re-submits exactly once', submits === 1, 'submits=' + submits);
ok('submitter (name/value) is preserved', lastSubmitter && lastSubmitter.name === 'act');

window.document.body.insertAdjacentHTML('beforeend', '<a id="lnk" href="#x" data-confirm="Go?" data-confirm-label="Go" data-confirm-safe="1">l</a>');
let clicks = 0;
window.document.getElementById('lnk').addEventListener('click', (e) => { e.preventDefault(); clicks++; });
window.document.getElementById('lnk').click(); await tick();
ok('link click is held back', clicks === 0 && btn('confirm').textContent === 'Go' && btn('confirm').classList.contains('btn-primary'));
btn('confirm').click(); await tick(); await tick();
ok('link action runs once after OK', clicks === 1, 'clicks=' + clicks);

off();
window.document.getElementById('lnk').click(); await tick();
ok('uninstall removes the delegation', clicks === 2 && dlg() === null);

/* ---- fallback ---- */
nativeConfirmCalls = 0;
ok('fallback NOT used while Bootstrap exists', (() => { const q = mod.confirmDialog({ body: 'x' }); btn('cancel').click(); return nativeConfirmCalls === 0 && q; })() !== false);
await tick();
delete window.bootstrap;
nativeConfirmAnswer = true;
ok('without Bootstrap: native confirm used, answer passed through', (await mod.confirmDialog({ body: 'x' })) === true && nativeConfirmCalls === 1);
nativeConfirmAnswer = false;
ok('without Bootstrap: chooseDialog falls back to stay on cancel', (await mod.chooseDialog({ choices })) === 'stay');
installBootstrap();

/* ---- tree-derived wiring (rule #34) ---- */
const footer = fs.readFileSync(path.join(PUB, 'manage', 'includes', 'admin-footer.php'), 'utf8');
ok('admin-footer imports the module and sets window.iHymnsConfirm',
   /\/js\/utils\/confirm-dialog\.js/.test(footer) && /window\.iHymnsConfirm\s*=/.test(footer) && /installConfirmDelegation\(/.test(footer));
const app = fs.readFileSync(path.join(PUB, 'js', 'app.js'), 'utf8');
ok('app.js imports and installs the delegation',
   /import \{ installConfirmDelegation \} from '\.\/utils\/confirm-dialog\.js'/.test(app) && /installConfirmDelegation\(document\)/.test(app));
const sw = fs.readFileSync(path.join(PUB, 'service-worker.js.php'), 'utf8');
ok('service worker precaches the module (app.js imports it)', sw.includes("'/js/utils/confirm-dialog.js'"));

/* The one allowed native confirm is the fallback: no other confirm( call in this module. */
const code = fs.readFileSync(MODULE, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const nativeCalls = (code.match(/window\.confirm\(/g) || []).length;
ok('native confirm appears only in the two fallback branches', nativeCalls === 2, 'count=' + nativeCalls);

console.log(failed ? `\n${failed} FAILED` : '\nAll passed');
process.exit(failed ? 1 : 0);
