/**
 * tests/test-reset-help-ui.js - the one-time "may your church help you back in?" question, its Settings list,
 * and the sign-in help link in the address (#2300 phase W3)
 *
 * ELI5
 * ----
 * Runs the real question code against pretend answers. It checks: the question is asked once per church and never
 * again (closing it counts as no); it is never asked of somebody who has an email address, or about a church with
 * nobody to help; the link's secret is taken out of the address bar the moment the page loads, and is read BEFORE
 * the router can wipe it; Settings can switch a yes back to no; and a failed save puts the switch back.
 *
 * Detailed (rule #34): the actions, key and wiring are derived from the source tree, and the mutation proofs at the
 * bottom break copies of the source (asking before remembering, reading the secret after the router, dropping the
 * email check) and require each to turn a row red.
 *
 * Usage: node tests/test-reset-help-ui.js
 */
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.join(__dirname, '..');
const PH = path.join(REPO, 'appWeb', 'public_html');
const JS = path.join(PH, 'js');
const url = (p) => pathToFileURL(p).href;
let failures = 0;
const check = (label, cond, detail = '') => { console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail)); if (!cond) failures++; };

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/login#reset_token=' + 'a'.repeat(40) });
const { window } = dom;
Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, CustomEvent: window.CustomEvent, Event: window.Event });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

const C = await import(url(path.join(JS, 'constants.js')));
const link = await import(url(path.join(JS, 'modules', 'reset-link.js')));
const rh = await import(url(path.join(JS, 'modules', 'reset-help.js')));
const owner = await import(url(path.join(JS, 'modules', 'account-data-owner.js')));

/* ---------- the address-bar secret ---------- */
console.log('The secret in the address');
const tok = link.takeResetTokenFromHash(window.location, window.history);
check('the token is returned', tok === 'a'.repeat(40));
check('and removed from the address bar', window.location.hash === '');
check('a second read finds nothing', link.takeResetTokenFromHash(window.location, window.history) === '');
window.history.replaceState(null, '', '/login#reset_token=short');
check('a malformed token is refused', link.takeResetTokenFromHash(window.location, window.history) === '');
window.history.replaceState(null, '', '/login#other=1');
check('another hash is left alone', link.takeResetTokenFromHash(window.location, window.history) === '' && window.location.hash === '#other=1');
window.history.replaceState(null, '', '/');

/* the page shell moves the secret before any analytics script runs */
{
    check('a stashed secret is taken once', (() => { const w = { __ihymnsResetHash: '#reset_token=' + 'e'.repeat(40) }; return link.takeStashedResetToken(w) === 'e'.repeat(40) && link.takeStashedResetToken(w) === ''; })());
    check('a malformed stashed secret is refused', link.takeStashedResetToken({ __ihymnsResetHash: '#reset_token=short' }) === '');
    const indexPhp = fs.readFileSync(path.join(PH, 'index.php'), 'utf8');
    const mover = indexPhp.indexOf('window.__ihymnsResetHash = h;');
    const firstTracker = Math.min(...['googletagmanager.com/gtag', 'plausible', 'clarity', 'usefathom', 'matomo'].map((k) => { const i = indexPhp.indexOf(k, indexPhp.indexOf('ANALYTICS')); return i < 0 ? Infinity : i; }));
    const scriptStart = indexPhp.lastIndexOf('<script', mover);
    check('index.php moves the secret in a nonce-carrying inline script, above every analytics script', mover > 0 && /<script nonce="<\?= \$cspNonce \?>">/.test(indexPhp.slice(scriptStart, scriptStart + 60)) && mover < firstTracker);
    check('user-auth takes the stashed secret first, at module load', /takeStashedResetToken\(window\) \|\| takeResetTokenFromHash\(window\.location, window\.history\)/.test(fs.readFileSync(path.join(JS, 'modules', 'user-auth.js'), 'utf8')));
}

/* the service worker never files a page under a "#fragment" */
{
    const sw = fs.readFileSync(path.join(PH, 'service-worker.js.php'), 'utf8');
    const start = sw.indexOf("if (event.request.mode === 'navigate') {");
    const end = sw.indexOf('inflightNavigations.set(navKey', start);
    const nav = sw.slice(start, end);
    check('a navigation is saved and looked up under the path and query only', start > 0 && end > start
        && /const navCacheKey = url\.origin \+ url\.pathname \+ url\.search;/.test(nav) && /cache\.put\(navCacheKey, clone\)/.test(nav) && /caches\.match\(navCacheKey\)/.test(nav)
        && !/cache\.put\(event\.request/.test(nav) && !/caches\.match\(event\.request\)/.test(nav));
}

/* a link pasted into a tab that is already open */
{
    const seen = [];
    check('the listener is installed once', link.installResetHashListener(window, (t) => seen.push(t)) === true && link.installResetHashListener(window, () => {}) === false);
    window.location.hash = '#reset_token=' + 'd'.repeat(40);
    await new Promise((r) => setTimeout(r, 10));
    check('a link pasted into an open tab opens the reset window with its secret', seen.length === 1 && seen[0] === 'd'.repeat(40));
    check('and the secret is removed from the address bar', window.location.hash === '');
    window.location.hash = '#something_else';
    await new Promise((r) => setTimeout(r, 10));
    check('another hash is ignored and left alone', seen.length === 1 && window.location.hash === '#something_else');
    window.history.replaceState(null, '', '/');
}

/* ---------- picking a church ---------- */
console.log('Who to ask');
const ch = (id, over = {}) => ({ org_id: id, name: 'Grace Church', admins: ['Ruth A.', 'Tom B.'], allowed: false, ...over });
check('no email, a church with admins: ask', rh.pickChurchToAsk({ churches: [ch(1)], hasEmail: false, asked: [] })?.org_id === 1);
check('has an email: never ask', rh.pickChurchToAsk({ churches: [ch(1)], hasEmail: true, asked: [] }) === null);
check('unknown email state: never ask', rh.pickChurchToAsk({ churches: [ch(1)], asked: [] }) === null);
check('no administrators: never ask', rh.pickChurchToAsk({ churches: [ch(1, { admins: [] })], hasEmail: false, asked: [] }) === null);
check('already said yes: never ask', rh.pickChurchToAsk({ churches: [ch(1, { allowed: true })], hasEmail: false, asked: [] }) === null);
check('already asked: never ask', rh.pickChurchToAsk({ churches: [ch(1)], hasEmail: false, asked: [1] }) === null);
check('a new church asks about itself', rh.pickChurchToAsk({ churches: [ch(1), ch(2)], hasEmail: false, asked: [1] })?.org_id === 2);
const words = rh.questionWords(ch(1));
check('the question names the church and its administrators', words.body.includes('Grace Church') && words.body.includes('Ruth A. and Tom B.'));

/* ---------- the question ---------- */
console.log('The question');
const toasts = [];
const mkApp = (signedIn = true) => ({ config: { apiUrl: '/api' }, userAuth: { isLoggedIn: () => signedIn, authHeaders: () => ({}) }, showToast: (m) => toasts.push(m), syncStorage() {} });
const mkPost = (state) => { const calls = []; const fn = async (action, body) => { calls.push({ action, body }); if (state.fail && body?.allowed) return { ok: false, status: 500, reason: null, data: null }; return { ok: true, status: 200, reason: 'ok', data: { has_email: state.hasEmail, churches: state.churches } }; }; fn.calls = calls; return fn; };
window.bootstrap = { Modal: class {} };      /* a page with its dialog library loaded */
const run = (o) => rh.maybeAskResetHelp({ doc: document, storage: localStorage, ...o });

localStorage.clear();
let post = mkPost({ hasEmail: false, churches: [ch(1)] });
let asks = 0;
let r = await run({ app: mkApp(), post, ask: async () => { asks++; return 'no'; } });
check('no is respected', r === 'no' && asks === 1);
check('and nothing is sent for a no', !post.calls.some((c) => c.body?.allowed));
r = await run({ app: mkApp(), post, ask: async () => { asks++; return 'yes'; } });
check('never asked a second time', r === 'nothing_to_ask' && asks === 1);

localStorage.clear();
post = mkPost({ hasEmail: false, churches: [ch(1)] });
r = await run({ app: mkApp(), post, ask: async () => null });
check('closing the question is no', r === 'no' && !post.calls.some((c) => c.body?.allowed));

localStorage.clear();
post = mkPost({ hasEmail: false, churches: [ch(1)] });
r = await run({ app: mkApp(), post, ask: async () => 'yes' });
check('yes is sent for that church only', r === 'yes' && post.calls.some((c) => c.body?.org_id === 1 && c.body?.allowed === true));

localStorage.clear();
post = mkPost({ hasEmail: false, churches: [ch(1)], fail: true });
r = await run({ app: mkApp(), post, ask: async () => 'yes' });
check('a failed save says so, and still does not ask again', r === 'could_not_save' && JSON.parse(localStorage.getItem(C.STORAGE_RESET_HELP_ASKED)).includes(1));

localStorage.clear();
post = mkPost({ hasEmail: true, churches: [ch(1)] });
asks = 0;
await run({ app: mkApp(), post, ask: async () => { asks++; return 'yes'; } });
check('somebody with an email is never asked', asks === 0);
check('signed out: nothing happens', (await run({ app: mkApp(false), post, ask: async () => 'yes' })) === 'not_signed_in' && post.calls.length === 1);

localStorage.clear();
document.body.innerHTML = '<div class="modal show"></div>';
post = mkPost({ hasEmail: false, churches: [ch(1)] });
r = await run({ app: mkApp(), post, ask: async () => 'yes', attempt: 99 });
check('not asked on top of another dialog', r === 'busy' && post.calls.length === 0);
document.body.innerHTML = '';
localStorage.setItem(C.STORAGE_SERVICE_MODE, '{"on":true}');
r = await run({ app: mkApp(), post, ask: async () => 'yes', attempt: 99 });
check('not asked during a service', r === 'busy');
localStorage.clear();
for (const key of ['ihymns_sf_presence', 'ihymns_lf_host', 'ihymns_lf_follow']) {
    window.sessionStorage.setItem(key, '{"token":"x"}');
    const before = post.calls.length;
    r = await run({ app: mkApp(), post, ask: async () => 'yes', attempt: 99 });
    check(`not asked while following or hosting a live session (${key})`, r === 'busy' && post.calls.length === before);
    window.sessionStorage.removeItem(key);
}
{
    /* a live session that starts while the request is on its way: checked again right before showing it */
    localStorage.clear();
    const slow = mkPost({ hasEmail: false, churches: [ch(1)] });
    const slowPost = async (a, b) => { const out = await slow(a, b); window.sessionStorage.setItem('ihymns_lf_host', 'ABC123'); return out; };
    let shown = 0;
    r = await run({ app: mkApp(), post: slowPost, ask: async () => { shown++; return 'yes'; }, attempt: 99 });
    check('a session that starts during the request stops the question, and it is not marked as asked', r === 'busy' && shown === 0 && readAskedNow() === 0);
    window.sessionStorage.removeItem('ihymns_lf_host');
}
function readAskedNow() { try { return JSON.parse(localStorage.getItem(C.STORAGE_RESET_HELP_ASKED) || '[]').length; } catch (_e) { return 0; } }
{
    /* no dialog library: it must not ask with the browser's own box, nor mark the church as asked */
    localStorage.clear();
    delete window.bootstrap;
    const p2 = mkPost({ hasEmail: false, churches: [ch(1)] });
    r = await rh.maybeAskResetHelp({ app: mkApp(), doc: document, storage: localStorage, post: p2 });
    check('without the dialog library it does not ask and does not mark it as asked', r === 'unavailable' && p2.calls.length === 0 && readAskedNow() === 0);
    window.bootstrap = { Modal: class {} };
}
localStorage.clear();

check('the answer is a personal key (cleared at sign-out)', owner.PERSONAL_DATA_KEYS.includes(C.STORAGE_RESET_HELP_ASKED));

/* ---------- Settings ---------- */
console.log('Settings');
const settingsPhp = fs.readFileSync(path.join(PH, 'includes', 'pages', 'settings.php'), 'utf8');
const idsOf = [...settingsPhp.matchAll(/id="(reset-help-[a-z-]+)"/g)].map((m) => m[1]);
const mount = () => { document.body.innerHTML = idsOf.map((id) => id === 'reset-help-list' ? `<div id="${id}"></div>` : id.endsWith('btn') ? `<button id="${id}"></button>` : `<div id="${id}" class="d-none"></div>`).join(''); };
mount();
post = mkPost({ hasEmail: false, churches: [ch(1, { allowed: true })] });
await rh.bindResetHelpSettings(document, mkApp(), localStorage, { post });
const sw = document.getElementById('reset-help-church-1');
check('a yes shows as on', sw && sw.checked === true);
check('the cancel button is shown for someone with no email', !document.getElementById('reset-help-cancel-row').classList.contains('d-none'));
sw.checked = false; sw.dispatchEvent(new window.Event('change'));
await new Promise((r2) => setTimeout(r2, 5));
check('switching off sends allowed:false', post.calls.some((c) => c.body?.org_id === 1 && c.body?.allowed === false));
mount();
post = mkPost({ hasEmail: false, churches: [ch(1, { allowed: true })] });
await rh.bindResetHelpSettings(document, mkApp(), localStorage, { post });
post.calls.length = 0;
const failing = async (a, b) => (b?.allowed === false ? { ok: false, status: 500, reason: null, data: null } : post(a, b));
mount();
await rh.bindResetHelpSettings(document, mkApp(), localStorage, { post: failing });
const sw2 = document.getElementById('reset-help-church-1');
sw2.checked = false; sw2.dispatchEvent(new window.Event('change'));
await new Promise((r2) => setTimeout(r2, 5));
check('a failed save puts the switch back', sw2.checked === true);
document.getElementById('reset-help-cancel-btn').click();
await new Promise((r2) => setTimeout(r2, 5));
check('cancel sends the cancel action', post.calls.some((c) => c.action === rh.RESET_LINK_CANCEL_ACTION));
mount();
await rh.bindResetHelpSettings(document, mkApp(), localStorage, { post: mkPost({ hasEmail: true, churches: [] }) });
check('with an email the cancel button stays hidden', document.getElementById('reset-help-cancel-row').classList.contains('d-none'));
mount();
await rh.bindResetHelpSettings(document, mkApp(false), localStorage, { post });
check('signed out: the card stays hidden', document.getElementById('reset-help-card').classList.contains('d-none'));

/* ---------- wiring derived from the tree ---------- */
console.log('Wiring');
const apiPhp = fs.readFileSync(path.join(PH, 'api.php'), 'utf8');
for (const a of [rh.RESET_HELP_ACTION, rh.RESET_LINK_CANCEL_ACTION]) check(`api.php serves ${a}`, apiPhp.includes(`case '${a}'`));
const ua = fs.readFileSync(path.join(JS, 'modules', 'user-auth.js'), 'utf8');
const capture = ua.indexOf('takeResetTokenFromHash(window.location');
check('user-auth reads the secret at module load (before any class code)', capture > 0 && capture < ua.indexOf('class UserAuth'));
const appJs = fs.readFileSync(path.join(JS, 'app.js'), 'utf8');
check('the capture runs before the router starts (user-auth is imported by app.js)', /from '\.\/modules\/user-auth\.js'/.test(appJs));
check('user-auth installs the question', /installResetHelpQuestion\(this\.app\)/.test(ua));
check('user-auth listens for a link pasted into an open tab', /installResetHashListener\(window, \(token\) => \{ this\._handleResetTokenLink\(token\); \}\)/.test(ua));
check('settings binds the card', /bindResetHelpSettings\(/.test(fs.readFileSync(path.join(JS, 'modules', 'settings.js'), 'utf8')));
check('every Settings id is in the page-ids snapshot', idsOf.every((id) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'fixtures', 'settings-page-ids.json'), 'utf8')).ids.includes(id)));
check('no innerHTML with server text', !/innerHTML\s*=/.test(fs.readFileSync(path.join(JS, 'modules', 'reset-help.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')));

/* ---------- mutation proofs ---------- */
console.log('Mutation proofs');
const src = fs.readFileSync(path.join(JS, 'modules', 'reset-help.js'), 'utf8');
const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'rh-mut-'));
fs.mkdirSync(path.join(tmpDir, 'modules'), { recursive: true });
fs.mkdirSync(path.join(tmpDir, 'utils'), { recursive: true });
for (const f of ['constants.js']) fs.copyFileSync(path.join(JS, f), path.join(tmpDir, f));
for (const f of fs.readdirSync(path.join(JS, 'utils'))) fs.copyFileSync(path.join(JS, 'utils', f), path.join(tmpDir, 'utils', f));
/* utils/api-client.js imports this one module (#2613). */
fs.copyFileSync(path.join(JS, 'modules', 'room-saving.js'), path.join(tmpDir, 'modules', 'room-saving.js'));
let n = 0;
async function mutated(find, repl) {
    if (!src.includes(find)) return null;
    const f = path.join(tmpDir, 'modules', `m${n++}.js`);
    fs.writeFileSync(f, src.replace(find, repl));
    return import(url(f));
}
let m = await mutated("if (!s || s.hasEmail !== false) return null;", "if (!s) return null;");
check('mutation: dropping the email check turns a row red', m && m.pickChurchToAsk({ churches: [ch(1)], hasEmail: true, asked: [] }) !== null);
m = await mutated("if (asked.includes(c.org_id)) continue;", "");
check('mutation: dropping the asked check turns a row red', m && m.pickChurchToAsk({ churches: [ch(1)], hasEmail: false, asked: [1] }) !== null);
m = await mutated("if (markAsked(storage, church.org_id)) app.syncStorage?.(STORAGE_RESET_HELP_ASKED);\n    const w", "const w");
localStorage.clear();
if (m) { await m.maybeAskResetHelp({ app: mkApp(), doc: document, storage: localStorage, post: mkPost({ hasEmail: false, churches: [ch(1)] }), ask: async () => 'no' }); }
check('mutation: not remembering the question turns a row red', m && readAskedLen() === 0);
function readAskedLen() { try { return JSON.parse(localStorage.getItem(C.STORAGE_RESET_HELP_ASKED) || '[]').length; } catch (_e) { return 0; } }
m = await mutated("if (!isQuietNow(doc, storage, session)) {\n        const attempt = (o.attempt || 0) + 1;\n        if (attempt <= ASK_RETRY_LIMIT) setTimeout(() => { maybeAskResetHelp({ ...o, attempt }); }, ASK_RETRY_MS);\n        return 'busy';\n    }\n\n    /* Remembered", "/* Remembered");
localStorage.clear();
if (m) {
    const slow2 = mkPost({ hasEmail: false, churches: [ch(1)] });
    await m.maybeAskResetHelp({ app: mkApp(), doc: document, storage: localStorage, post: async (a, b) => { const out = await slow2(a, b); window.sessionStorage.setItem('ihymns_lf_host', 'ABC'); return out; }, ask: async () => 'no' });
    window.sessionStorage.removeItem('ihymns_lf_host');
}
check('mutation: not re-checking right before asking turns a row red', m && readAskedLen() === 1);
m = await mutated("if (!o.ask && !(doc.defaultView?.bootstrap?.Modal)) return 'unavailable';", "");
localStorage.clear();
delete window.bootstrap;
if (m) { await m.maybeAskResetHelp({ app: mkApp(), doc: document, storage: localStorage, post: mkPost({ hasEmail: false, churches: [ch(1)] }) , ask: undefined }).catch(() => {}); }
window.bootstrap = { Modal: class {} };
check('mutation: asking without the dialog library turns a row red', m && readAskedLen() === 1);
m = await mutated("for (const key of SESSION_LIVE_KEYS) {", "for (const key of []) {");
window.sessionStorage.setItem('ihymns_sf_presence', '{"token":"x"}');
check('mutation: ignoring live sessions turns a row red', m && m.isQuietNow(document, localStorage, window.sessionStorage) === true);
window.sessionStorage.removeItem('ihymns_sf_presence');
fs.rmSync(tmpDir, { recursive: true, force: true });
check('the mutation harness really mutated (no skipped mutation)', n === 6);

console.log(failures ? `\n${failures} FAILED` : '\nALL PASS');
process.exit(failures ? 1 : 0);
