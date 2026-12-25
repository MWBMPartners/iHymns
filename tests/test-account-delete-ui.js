/**
 * tests/test-account-delete-ui.js - "Delete my account" on the web asks twice and explains every refusal (PR 2c-2, epic #2180)
 *
 * ELI5
 * ----
 * This plays the real "Delete my account" panel in a pretend browser (jsdom) with a pretend server. It checks that nothing is
 * sent until the person has typed DELETE, that the password (or email code) goes with it, that every kind of refusal is
 * explained in plain words chosen by the HTTP status and reason code (never the server's wording), that a refusal keeps the
 * person signed in with their saved songs, and that a successful delete clears this browser and signs out.
 *
 * Detailed (rule #34): the markup comes from the REAL settings.php, the clearing is done by the REAL UserAuth, and the
 * statuses the page explains are the statuses the REAL account_delete case in api.php can answer (read from the source, so a
 * new status there that this page does not explain fails here). Mutation proofs (recorded in the 2c-2 commit): the typed
 * word not required (the "nothing is sent" row goes red), the 409 branch ignoring the reason (the paused-site row goes red),
 * the browser not cleared after success (the clearing row goes red).
 *
 * Usage: node tests/test-account-delete-ui.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PUB = path.join(__dirname, '..', 'appWeb', 'public_html');
const MODULES = path.join(PUB, 'js', 'modules');
const url = (p) => pathToFileURL(p).href;
let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + String(detail).slice(0, 300)));
    if (!cond) failures++;
};
const flush = (ms = 30) => new Promise((r) => setTimeout(r, ms));

const settingsPhp = fs.readFileSync(path.join(PUB, 'includes', 'pages', 'settings.php'), 'utf8');
const apiSrc = fs.readFileSync(path.join(PUB, 'api.php'), 'utf8');
const cardHtml = (/<div class="card card-settings[^"]*" id="settings-account-data-card" data-account-data-card>[\s\S]*?id="account-delete-cancel">Cancel<\/button>\s*<\/div>\s*<\/div>\s*<\/div>\s*<\/div>/.exec(settingsPhp) || [''])[0];

const M = await import(url(path.join(MODULES, 'account-data.js')));
const C = await import(url(path.join(PUB, 'js', 'constants.js')));
const api = await import(url(path.join(PUB, 'js', 'utils', 'api-client.js')));
api.setAuthHeaderProvider(() => ({ Authorization: 'Bearer t' }));

console.log('\nthe markup\n');
check('the delete panel is in the card, closed until asked, with a password box, an email-code route, the typed word and a disabled button',
    cardHtml.includes('id="account-delete-panel" class="d-none') && cardHtml.includes('id="account-delete-password"') && cardHtml.includes('id="account-delete-code"')
    && cardHtml.includes('id="account-delete-typed"') && /id="account-delete-go" disabled/.test(cardHtml));
check('there is no inline script (rule #30)', !/<script/i.test(cardHtml));
check('the password box tells the browser it is a current password, and the code box that it is a one-time code', cardHtml.includes('autocomplete="current-password"') && cardHtml.includes('autocomplete="one-time-code"'));

console.log('\nthe pure rules\n');
check('only the exact word counts (spaces around it are fine)', ['DELETE', ' DELETE '].every(M.deleteConfirmationOk) && ['delete', 'Delete', 'DELET', '', null, undefined, 'DELETE ME'].every((x) => !M.deleteConfirmationOk(x)));
check('the body carries the password and the typed word', JSON.stringify(M.buildDeleteBody({ password: 'pw', typed: 'DELETE' })) === JSON.stringify({ password: 'pw', confirm: 'DELETE' }));
check('with no password the email code is used instead', JSON.stringify(M.buildDeleteBody({ emailCode: ' 123456 ', typed: 'DELETE' })) === JSON.stringify({ email_code: '123456', confirm: 'DELETE' }));
check('the typed word is never claimed when it was not typed', !('confirm' in M.buildDeleteBody({ password: 'pw', typed: 'nope' })));
const statuses = [400, 401, 403, 409, 429, 503, 500];
check('every refusal has its own sentence, chosen by status', new Set(statuses.map((s) => M.deleteMessageForResponse(s))).size === statuses.length);
check('a paused site (409 with its reason) is explained differently from "you are the only administrator" (409 without)',
    M.deleteMessageForResponse(409, C.ACCOUNT_WRITES_OFF_REASON) !== M.deleteMessageForResponse(409, null) && /paused/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_WRITES_OFF_REASON)) && /administrator/i.test(M.deleteMessageForResponse(409, null)));
check('a recent-help refusal (409 with its reason) says "Delete now" is not available yet and offers to try later or contact the team',
    /Delete now.*not available/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON)) && /try again in a few days/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON))
    && /contact the iHymns team/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON)));
const phpGate = fs.readFileSync(path.join(PUB, 'includes', 'account_deletion_gate.php'), 'utf8');
check('the "30 days not offered" reason is the same word in PHP and in the browser constants (rule #35)',
    (phpGate.match(/ACCOUNT_DELETION_UNAVAILABLE_REASON = '([a-z_]+)'/) || [])[1] === C.ACCOUNT_DELETE_GRACE_UNAVAILABLE_REASON);
check('a refused 30-day request says nothing changed and never suggests it was sent as "now"',
    /not available/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_GRACE_UNAVAILABLE_REASON)) && /Nothing has been changed/i.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_GRACE_UNAVAILABLE_REASON)));
check('the request carries `when` only when one was chosen', M.buildDeleteBody({ password: 'p', typed: 'DELETE', when: 'grace' }).when === 'grace' && M.buildDeleteBody({ password: 'p', typed: 'DELETE', when: 'bogus' }).when === undefined && M.buildDeleteBody({ password: 'p', typed: 'DELETE' }).when === undefined);
{
    const calls = [];
    const fake = async (u, o) => { calls.push(JSON.parse(o.body)); return new Response(JSON.stringify({ reason: C.ACCOUNT_DELETE_GRACE_UNAVAILABLE_REASON }), { status: 409 }); };
    const r = await M.deleteAccount({ password: 'p', typed: 'DELETE', when: 'grace' }, { request: fake });
    check('a refused 30-day request is sent exactly once and is never retried as "now"', calls.length === 1 && calls[0].when === 'grace' && r.ok === false);
    const ok = async () => new Response(JSON.stringify({ ok: true, scheduled: true, deleted: false, deletionDueAt: '2027-01-24T03:00:00Z' }), { status: 200 });
    const r2 = await M.deleteAccount({ password: 'p', typed: 'DELETE', when: 'grace' }, { request: ok });
    check('a scheduled answer is reported as scheduled with its date, not as deleted', r2.ok === true && r2.scheduled === true && r2.deletionDueAt === '2027-01-24T03:00:00Z');
}
check('the panel offers the two choices, with 30 days first and ticked, and the 30-day row hidden until the site offers it',
    cardHtml.includes('id="account-delete-when-grace" value="grace" checked') && cardHtml.includes('id="account-delete-when-now" value="now"') && /id="account-delete-grace-row"/.test(cardHtml) && cardHtml.indexOf('account-delete-when-grace') < cardHtml.indexOf('account-delete-when-now') && cardHtml.includes('Download your data first.'));
const acctSrc = fs.readFileSync(path.join(MODULES, 'account-data.js'), 'utf8');
check('the unsent-changes question is asked before a delete is sent', /signOutGuardActive\(app\) && \(await confirmSignOut\(app/.test(acctSrc) && acctSrc.search(/signOutGuardActive\(app\) && \(await confirmSignOut\(app/) < acctSrc.indexOf('await deleteAccount({'));
check('the 30-day choice is shown only when the site says it is offered', /config\?\.accountDeletion === true/.test(acctSrc));
const authSrc = fs.readFileSync(path.join(MODULES, 'user-auth.js'), 'utf8');
check('every password / email / device sign-in route tells the person their deletion was cancelled', (authSrc.match(/_welcomeBackIfDeletionCancelled\(/g) || []).length >= 4 && /Welcome back\. Your account will not be deleted\./.test(authSrc));
check('a person with no email is told to write the date down', /We have no email address for you, so we can't remind you\. Write this date down\./.test(acctSrc));
check('and it is chosen by the reason word, not by the sentence, and differs from the other 409s',
    new Set([M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON), M.deleteMessageForResponse(409, C.ACCOUNT_WRITES_OFF_REASON), M.deleteMessageForResponse(409, null)]).size === 3);
/* The server's own statuses: read from the real case, so one added there must be explained here. */
const a = apiSrc.indexOf("case 'account_delete'");
const b = apiSrc.indexOf("\n        case '", a + 10);
const caseText = apiSrc.slice(a, b);
const served = [...new Set([...caseText.matchAll(/sendJson\([^;]*?,\s*(\d{3})\)/g)].map((m) => Number(m[1])))].filter((n) => n >= 400);
const explained = new Set([400, 401, 403, 409, 429, 503]);
check('every error status account_delete can answer is one this page explains (' + served.join(', ') + ')', served.length >= 4 && served.every((n) => explained.has(n) || n === 405));

console.log('\nsending\n');
const respond = (status, body = {}) => ({ ok: status >= 200 && status < 300, status, clone() { return this; }, json: async () => body, headers: { get: () => null } });
{
    const calls = [];
    const r = await M.deleteAccount({ password: 'pw', typed: 'nope' }, { request: async (...x) => { calls.push(x); return respond(200); } });
    check('nothing is sent unless the word was typed', calls.length === 0 && r.ok === false && /DELETE/.test(r.message));
}
{
    const calls = [];
    const r = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async (u, init) => { calls.push({ u, init }); return respond(200, { ok: true, deleted: true }); } });
    check('a confirmed request is a POST to account_delete with the sign-in and the body', r.ok === true && calls.length === 1 && calls[0].u === '/api?action=account_delete'
        && calls[0].init.method === 'POST' && calls[0].init.auth === true && JSON.parse(calls[0].init.body).password === 'pw' && JSON.parse(calls[0].init.body).confirm === 'DELETE');
}
for (const [status, body, word] of [[409, { reason: C.ACCOUNT_DELETE_RECENT_HELP_REASON }, /Delete now.*not available/i], [401, {}, /did not match/i], [409, { reason: C.ACCOUNT_WRITES_OFF_REASON }, /paused/i], [409, { error: 'Transfer Global Admin to another account first.' }, /administrator/i], [429, {}, /wait/i], [503, {}, /nothing has been changed/i]]) {
    const r = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async () => respond(status, body) });
    check(`a ${status}${body.reason ? ' (' + body.reason + ')' : ''} is explained in plain words`, r.ok === false && r.status === status && word.test(r.message), r.message);
}
{
    /* PR 2c review: a request cut off AFTER it was sent may have been finished by the server, so "nothing has been changed" would be a lie. */
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: false }, configurable: true, writable: true });
    const calls = [];
    const off = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async (...x) => { calls.push(x); return respond(200); } });
    check('known to be offline BEFORE sending: nothing is sent, and it says nothing has been changed', off.ok === false && off.status === 0 && calls.length === 0 && /nothing has been changed/i.test(off.message));
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });
    const cut = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async () => { throw new TypeError('connection reset'); } });
    check('a request cut off after it was sent: it does NOT claim nothing changed; it says the result is unknown and how to find out (sign in again)',
        cut.ok === false && cut.unknown === true && !/nothing has been changed/i.test(cut.message) && /cannot tell whether/i.test(cut.message) && /try signing in again/i.test(cut.message), cut.message);
    for (const status of [502, 504]) {
        const g = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async () => respond(status, {}) });
        check(`a ${status} from a gateway is treated as "result unknown" too`, g.ok === false && !/nothing has been changed/i.test(g.message) && /cannot tell whether/i.test(g.message), g.message);
    }
    check("the server's own 500 and 503 (which leave the account untouched) still say nothing changed", [500, 503].every((st) => /nothing has been changed/i.test(M.deleteMessageForResponse(st))));
}
{
    check('the 400 explanation tells an Apple-only account with no email to use the app instead (no dead end)', /Apple/.test(M.deleteMessageForResponse(400)) && /iHymns app/.test(M.deleteMessageForResponse(400)) && /Danger Zone/.test(M.deleteMessageForResponse(400)));
    check('the panel itself says so up front, before anyone is stuck', /only signs in with Apple[\s\S]*iHymns app/.test(cardHtml));
    const cap = await M.requestEmailCode('me@example.test', { request: async () => respond(403, { reason: 'captcha_required', error: 'x' }) });
    check('the email-code route says plainly when the site wants a robot check this page cannot show (no widget, no vague "try later")', cap.ok === false && cap.status === 403 && /robot/i.test(cap.message) && /password/i.test(cap.message) && !/try again later/i.test(cap.message), cap.message);
    const other = await M.requestEmailCode('me@example.test', { request: async () => respond(403, { reason: 'something_else' }) });
    check('any other 403 keeps the general message', /could not be sent/i.test(other.message));
}
{
    const sent = [];
    const ok = await M.requestEmailCode('me@example.test', { request: async (u, init) => { sent.push({ u, body: JSON.parse(init.body) }); return respond(200, { ok: true }); } });
    check('the email code is asked for with the address, and the answer does not reveal whether the address exists', ok.ok === true && sent[0].u === '/api?action=auth_email_login_request' && sent[0].body.email === 'me@example.test' && /if that address/i.test(ok.message));
    check('an empty address asks nothing', (await M.requestEmailCode('', { request: async () => { throw new Error('should not be called'); } })).ok === false);
}

console.log('\nthe panel in a browser\n');
async function page({ status = 200, body = {}, offered = false, modal = false } = {}) {
    const dom = new JSDOM(`<!doctype html><html><body>${cardHtml}</body></html>`, { url: 'https://example.test/settings' });
    const { window } = dom;
    Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, CustomEvent: window.CustomEvent, Event: window.Event, Element: window.Element });
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    const requests = [];
    globalThis.fetch = async (input, init = {}) => {
        const u = new URL(String(input), 'https://example.test/');
        requests.push({ action: u.searchParams.get('action'), method: init.method, body: init.body ? JSON.parse(init.body) : null, headers: init.headers });
        return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
    };
    /* the REAL UserAuth, so the clearing is the real clearing */
    const { UserAuth } = await import(url(path.join(MODULES, 'user-auth.js')) + '?t=' + Math.random());
    if (modal) {
        /* A tiny stand-in for Bootstrap's modal: show() does nothing, hide() says it was hidden. */
        window.bootstrap = { Modal: class { constructor(el) { this.el = el; } show() {} hide() { this.el.dispatchEvent(new window.Event('hidden.bs.modal')); } dispose() {} } };
    }
    const app = { config: { apiUrl: '/api', accountDeletion: offered }, syncStorage() {}, toasts: [], showToast(m) { this.toasts.push(m); }, router: { navigated: [], navigate(p) { this.navigated.push(p); } } };
    app.userAuth = new UserAuth(app);
    app.userAuth.saveCredentials('tok', { id: 7, username: 'ann', email: 'ann@example.test' });
    window.localStorage.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'MP-1', tags: [] }]));
    window.localStorage.setItem(C.STORAGE_SETLISTS, JSON.stringify([{ id: 'sl-1', name: 'Mine', songs: [] }]));
    window.localStorage.setItem(C.STORAGE_CUSTOM_TAGS, JSON.stringify(['Sunday']));
    window.localStorage.setItem('ihymns_theme', 'dark');   /* a display setting, not personal data */
    window.iHymnsApp = app;
    M.bootAccountDataCard();
    const $ = (id) => window.document.getElementById(id);
    return { window, app, requests, $ };
}
{
    const { window, requests, $ } = await page();
    check('the panel starts closed and the delete button starts disabled', $('account-delete-panel').classList.contains('d-none') && $('account-delete-go').disabled === true);
    $('account-delete-open').click();
    check('opening the panel shows it and says so for assistive technology, and puts the email in the code route', !$('account-delete-panel').classList.contains('d-none') && $('account-delete-open').getAttribute('aria-expanded') === 'true' && $('account-delete-email').value === 'ann@example.test');
    $('account-delete-password').value = 'pw';
    $('account-delete-typed').value = 'delet';
    $('account-delete-typed').dispatchEvent(new window.Event('input'));
    check('the button stays disabled until the word is typed in full', $('account-delete-go').disabled === true);
    $('account-delete-go').click();
    await flush();
    check('a click on the disabled button sends nothing', requests.length === 0);
    $('account-delete-typed').value = 'DELETE';
    $('account-delete-typed').dispatchEvent(new window.Event('input'));
    check('typing the word enables the button', $('account-delete-go').disabled === false);
    $('account-delete-cancel').click();
    check('cancel closes the panel and wipes what was typed', $('account-delete-panel').classList.contains('d-none') && $('account-delete-password').value === '' && $('account-delete-typed').value === '' && $('account-delete-go').disabled === true);
    check('cancelling sent nothing and kept the person signed in', requests.length === 0 && window.iHymnsApp.userAuth.isLoggedIn());
}
{
    const { window, app, requests, $ } = await page({ status: 409, body: { reason: C.ACCOUNT_WRITES_OFF_REASON } });
    $('account-delete-open').click();
    $('account-delete-password').value = 'pw'; $('account-delete-typed').value = 'DELETE';
    $('account-delete-typed').dispatchEvent(new window.Event('input'));
    $('account-delete-go').click();
    await flush(60);
    check('one request, to account_delete, with the same-origin header, the password and the typed word', requests.length === 1 && requests[0].action === 'account_delete' && requests[0].method === 'POST'
        && requests[0].headers.get('X-Requested-With') === 'XMLHttpRequest' && requests[0].body.password === 'pw' && requests[0].body.confirm === 'DELETE', JSON.stringify(requests));
    check('a refusal (paused site) is explained on the page', /paused/i.test($('account-delete-msg').textContent) && !$('account-delete-msg').classList.contains('d-none'));
    check('a refusal keeps the person signed in with all their saved songs', app.userAuth.isLoggedIn() && JSON.parse(window.localStorage.getItem(C.STORAGE_FAVORITES)).length === 1 && app.router.navigated.length === 0);
    check('the button works again after a refusal', $('account-delete-go').disabled === false);
}
{
    const { window, app, requests, $ } = await page({ status: 200, body: { ok: true, deleted: true } });
    $('account-delete-open').click();
    $('account-delete-password').value = 'pw'; $('account-delete-typed').value = 'DELETE';
    $('account-delete-typed').dispatchEvent(new window.Event('input'));
    $('account-delete-go').click();
    await flush(60);
    check('a successful delete signs this browser out', requests.length === 1 && !app.userAuth.isLoggedIn());
    const ls = window.localStorage;
    check("...and clears the person's saved songs, set lists and tags from this browser (and puts no copy aside)",
        ls.getItem(C.STORAGE_FAVORITES) === null && ls.getItem(C.STORAGE_SETLISTS) === null && ls.getItem(C.STORAGE_CUSTOM_TAGS) === null
        && !Array.from({ length: ls.length }, (_, i) => ls.key(i)).some((k) => k.startsWith(C.STORAGE_STASH_PREFIX)));
    check('...but leaves display settings alone', ls.getItem('ihymns_theme') === 'dark');
    check('...and takes the person to the home page with a toast', app.router.navigated.join() === '/' && app.toasts.length === 1);
}

{
    console.log('\nthe 30-day choice and its date\n');
    const due = '2027-01-24T10:00:00Z';
    const { window, app, requests, $ } = await page({ status: 200, body: { ok: true, scheduled: true, deleted: false, deletionDueAt: due }, offered: true, modal: true });
    $('account-delete-open').click();
    check('where the site offers it, the 30-day choice is shown and ticked', !$('account-delete-grace-row').classList.contains('d-none') && $('account-delete-when-grace').checked === true);
    $('account-delete-password').value = 'pw'; $('account-delete-typed').value = 'DELETE';
    $('account-delete-typed').dispatchEvent(new window.Event('input'));
    $('account-delete-go').click();
    await flush(80);
    check('the request asks for "grace"', requests.length === 1 && requests[0].body.when === 'grace', JSON.stringify(requests));
    check('the person is signed out and the "Your data" card is hidden', !app.userAuth.isLoggedIn() && window.document.getElementById('settings-account-data-card').classList.contains('d-none'));
    const dlg = window.document.querySelector('.modal[role="alertdialog"]');
    check('the date is shown in the shared dialog, which is outside the card', !!dlg && !window.document.getElementById('settings-account-data-card').contains(dlg) && /2027-01-24/.test(dlg.textContent), dlg ? dlg.textContent : 'no dialog');
    check('...with the cancel-by-signing-in wording', !!dlg && /Sign in before then to cancel/.test(dlg.textContent));
    check('...and, with an email address on the account, the reminder wording', !!dlg && /reminder 3 days before/.test(dlg.textContent));
    check('the dialog stays until it is closed (still there after the sign-out has finished)', !!window.document.querySelector('.modal[role="alertdialog"]'));
    window.document.querySelector('.modal[role="alertdialog"] button[data-choice="ok"]').click();
    await flush(20);
    check('closing it removes it', !window.document.querySelector('.modal[role="alertdialog"]'));
}
{
    const line = M.scheduledDeletionMessage('2027-01-24T10:00:00Z', false);
    check('with no email address the words ask the person to write the date down', /Write this date down/.test(line) && /cancel/.test(line) && !/reminder/.test(line));
}
{
    check('the 7-day refusal says "reset" and drops the 30-day offer where it is not offered',
        /password was reset/.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON, false)) && !/Delete in 30 days/.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON, false))
        && /Delete in 30 days/.test(M.deleteMessageForResponse(409, C.ACCOUNT_DELETE_RECENT_HELP_REASON, true)));
    const r = await M.deleteAccount({ password: 'pw', typed: 'DELETE' }, { request: async () => respond(409, { reason: C.ACCOUNT_DELETE_RECENT_HELP_REASON, graceOffered: false }) });
    check('the reply\'s graceOffered field is honoured', r.ok === false && !/Delete in 30 days/.test(r.message));
}
{
    console.log('\nevery config key the scripts read is written by index.php (tree-derived)\n');
    const indexSrc = fs.readFileSync(path.join(PUB, 'index.php'), 'utf8');
    const readKeys = new Map();
    const walk = (dir) => { for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, e.name);
        if (e.isDirectory()) { if (e.name !== 'vendor') walk(full); continue; }
        if (!e.name.endsWith('.js')) continue;
        const text = fs.readFileSync(full, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
        for (const m of text.matchAll(/iHymnsApp\??\.config\??\.([A-Za-z_]+)/g)) { if (!readKeys.has(m[1])) readKeys.set(m[1], path.relative(PUB, full)); }
    } };
    walk(path.join(PUB, 'js'));
    check('the scan found the keys that scripts read (at least accountDeletion)', readKeys.has('accountDeletion'), [...readKeys.keys()].join(','));
    for (const [key, file] of readKeys) {
        check(`index.php writes "${key}" (read by ${file})`, new RegExp(`'${key}'\\s*=>`).test(indexSrc));
    }
    check('index.php writes accountDeletion from the real switch', /'accountDeletion'\s*=>\s*accountDeletionActiveHere\(\)/.test(indexSrc));
}

if (failures) { console.log(`\n${failures} failure(s)`); process.exit(1); }
console.log('\nall passed');
