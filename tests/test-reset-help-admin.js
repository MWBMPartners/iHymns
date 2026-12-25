/**
 * tests/test-reset-help-admin.js - the "Help them sign in" window for administrators (#2300 phase W3)
 *
 * ELI5
 * ----
 * Runs the real window code against a pretend server. It checks: the right API action for each kind of button, the
 * words for each answer, that the button is off while a request waits, that the link is shown once and wiped when
 * the window closes, that a wrong proof shows no link, and that both pages carry the button and the one shared window.
 *
 * Detailed (rule #34): the buttons and pages are found from the source tree; the mutation proofs break copies of the
 * module (wrong action, link kept after close, no double-click guard) and require a red row each.
 *
 * Usage: node tests/test-reset-help-admin.js
 */
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PH = path.join(__dirname, '..', 'appWeb', 'public_html');
const JS = path.join(PH, 'js');
const url = (p) => pathToFileURL(p).href;
let failures = 0;
const check = (label, cond, detail = '') => { console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail)); if (!cond) failures++; };

const partial = fs.readFileSync(path.join(PH, 'manage', 'includes', 'reset-help-dialog.php'), 'utf8').split('<script')[0].replace(/<\?php[\s\S]*?\?>/g, '');
const dom = new JSDOM('<!doctype html><html><body>' + partial +
    '<button id="b1" data-reset-help-admin="church" data-org-id="7" data-user-id="9" data-username="Sam"></button>' +
    '<button id="b2" data-reset-help-admin="site" data-user-id="12" data-username="Pat"></button></body></html>', { url: 'https://example.test/manage/' });
const { window } = dom;
Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, CustomEvent: window.CustomEvent, Event: window.Event, Element: window.Element });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

const mod = await import(url(path.join(JS, 'modules', 'reset-help-admin.js')));

console.log('Words and requests');
check('church kind asks for the church action', mod.actionFor('church') === 'org_admin_member_reset_link');
check('site kind asks for the site action', mod.actionFor('site') === 'admin_user_reset_link');
check('an unknown kind asks for nothing', mod.actionFor('x') === '');
check('church body carries the church', mod.buildBody({ kind: 'church', orgId: 7, userId: 9, password: 'p' }).org_id === 7);
check('site body has no church', !('org_id' in mod.buildBody({ kind: 'site', orgId: 7, userId: 9, password: 'p' })));
check('the password wins over a code, never both', (() => { const b = mod.buildBody({ kind: 'site', userId: 9, password: 'p', emailCode: '1' }); return b.password === 'p' && !('email_code' in b); })());
check('409 not_eligible says to contact the team', /contact the iHymns team/.test(mod.outcomeWords(409, 'not_eligible').text));
check('429 does not claim links were made', !/links have been made/i.test(mod.outcomeWords(429, null).text));
check('429 and 503 have their own words', mod.outcomeWords(429, null).text !== mod.outcomeWords(503, null).text);
check('a refusal for any reason says the same thing', mod.outcomeWords(401, 'wrong_password').text === mod.outcomeWords(401, 'reauth_failed').text);

console.log('The window');
const $ = (id) => document.getElementById(id);
const calls = [];
let reply = { status: 200, reason: 'ok', link: 'https://ihymns.app/login#reset_token=' + 'b'.repeat(40) };
let release = null;
const send = (kind, body) => { calls.push({ kind, body }); return new Promise((res) => { const done = () => res(reply); if (release === 'hold') release = done; else done(); }); };
mod.bindAdminResetHelp(document, { requestLink: send, clipboard: { writeText: async () => {} }, window });
mod.bindAdminResetHelp(document, { requestLink: send });   // twice is safe
$('b1').click();
check('opening names the person', $('reset-help-admin-who').textContent === 'Sam');
$('reset-help-admin-password').value = 'secret';
await $('reset-help-admin-go').click();
await new Promise((r) => setTimeout(r, 5));
check('one request, for the church kind', calls.length === 1 && calls[0].kind === 'church' && calls[0].body.org_id === 7 && calls[0].body.user_id === 9);
check('the link is shown', $('reset-help-admin-link').value.includes('#reset_token='));
check('the password field is emptied', $('reset-help-admin-password').value === '');
check('the button stays off after a link (one request, one link)', $('reset-help-admin-go').disabled === true);
$('reset-help-admin-go').click();
await new Promise((r) => setTimeout(r, 5));
check('a second click makes no second link', calls.length === 1);
modalHidden();
function modalHidden() { $('reset-help-admin-modal').dispatchEvent(new window.Event('hidden.bs.modal')); }
check('closing wipes the link', $('reset-help-admin-link').value === '' && $('reset-help-admin-result').classList.contains('d-none'));

reply = { status: 401, reason: 'reauth_failed', link: null };
$('b2').click();
$('reset-help-admin-password').value = 'wrong';
$('reset-help-admin-go').click();
await new Promise((r) => setTimeout(r, 5));
check('site kind used for the site button', calls[1].kind === 'site' && !('org_id' in calls[1].body));
check('a wrong proof shows no link', $('reset-help-admin-link').value === '');
check('and the person can try again', $('reset-help-admin-go').disabled === false);
reply = { status: 429, reason: 'rate_limited', link: null };
$('reset-help-admin-password').value = 'x';
$('reset-help-admin-go').click();
await new Promise((r) => setTimeout(r, 5));
check('too many links turns the button off for now', $('reset-help-admin-go').disabled === true);

console.log('Wiring');
const users = fs.readFileSync(path.join(PH, 'manage', 'users.php'), 'utf8');
const orgs = fs.readFileSync(path.join(PH, 'manage', 'my-organisations.php'), 'utf8');
check('users.php has the site button and the shared window', /data-reset-help-admin="site"/.test(users) && /reset-help-dialog\.php/.test(users));
check('my-organisations.php has the church button and the shared window', /data-reset-help-admin="church"/.test(orgs) && /reset-help-dialog\.php/.test(orgs));
check('the site button is gated by the same entitlement as the action', /edit_users[^\n]*\)\): \?>\s*\n\s*<button[^>]*Help them sign in/.test(users));
check('the church button never shows for yourself', /!== \$userId[^\n]*\): \?>\s*\n\s*<button[^>]*Help them sign in/.test(orgs));
check('the church button shows only where the viewer really leads that church (not just any site administrator)', /!== \$userId && \$leadsThisOrg\(\$orgId\)\): \?>\s*\n\s*<button[^>]*Help them sign in/.test(orgs) && /\$leadsThisOrg = static function[^}]*userIsOrgAdminOf\(\$userId\)/.test(orgs));
check('"has an email" and "not set up" are explained, and any other 409 stays one general answer',
    /Forgot password/.test(mod.outcomeWords(409, 'has_email').text) && /not set up/.test(mod.outcomeWords(409, 'not_ready').text)
    && mod.outcomeWords(409, 'not_eligible').text === mod.outcomeWords(409, 'anything').text && /contact the iHymns team/.test(mod.outcomeWords(409, 'not_eligible').text));
const src = fs.readFileSync(path.join(JS, 'modules', 'reset-help-admin.js'), 'utf8');
check('no innerHTML', !/innerHTML\s*=/.test(src.replace(/\/\*[\s\S]*?\*\//g, '')));
check('the link is never logged or stored', !/console\.|localStorage|sessionStorage/.test(src.replace(/\/\*[\s\S]*?\*\//g, '')));


console.log('Late replies, closing and double clicks');
async function scenario(m) {
    const d = new JSDOM('<!doctype html><html><body>' + partial +
        '<button id="b1" data-reset-help-admin="church" data-org-id="7" data-user-id="9" data-username="Sam"></button>' +
        '<button id="b2" data-reset-help-admin="site" data-user-id="12" data-username="Pat"></button></body></html>', { url: 'https://example.test/manage/' });
    Object.assign(globalThis, { window: d.window, document: d.window.document, Element: d.window.Element, Event: d.window.Event });
    const doc = d.window.document;
    const g = (id) => doc.getElementById(id);
    const tick = () => new Promise((r) => setTimeout(r, 5));
    const waiting = [];
    let asked = 0;
    const send = () => { asked++; return new Promise((res) => waiting.push(() => res({ status: 200, reason: 'ok', link: 'https://x.test/login#reset_token=' + 'c'.repeat(40) }))); };
    const flush = async () => { waiting.splice(0).forEach((f) => f()); await tick(); };
    const close = () => g('reset-help-admin-modal').dispatchEvent(new d.window.Event('hidden.bs.modal'));
    m.bindAdminResetHelp(doc, { requestLink: send, window: d.window });
    const out = {};
    g('b1').click(); g('reset-help-admin-password').value = 'p';
    g('reset-help-admin-go').click(); await tick();
    g('reset-help-admin-go').click(); await tick();
    out.oneRequest = asked === 1;
    close(); g('b2').click();
    await flush();
    out.lateReplyIgnored = g('reset-help-admin-link').value === ''
        && g('reset-help-admin-result').classList.contains('d-none')
        && g('reset-help-admin-who').textContent === 'Pat';
    close();
    g('b1').click(); g('reset-help-admin-password').value = 'p';
    g('reset-help-admin-go').click(); await tick(); await flush();
    const shown = g('reset-help-admin-link').value !== '';
    close();
    out.linkGoneAfterClose = shown && g('reset-help-admin-link').value === '';
    close(); g('b1').click(); g('reset-help-admin-password').value = 'p';
    g('reset-help-admin-go').click(); await tick();
    close();
    await flush();
    out.lateReplyAfterCloseIgnored = g('reset-help-admin-link').value === '';
    close(); g('b1').click(); await flush();
    const before = asked;
    g('reset-help-admin-password').value = ''; g('reset-help-admin-code').value = '  ';
    g('reset-help-admin-go').click(); await tick();
    out.noEmptyProofSent = asked === before && !g('reset-help-admin-msg').classList.contains('d-none');
    return out;
}
const real = await scenario(mod);
check('a double click makes one request', real.oneRequest);
check('a late reply never fills the window now open for someone else', real.lateReplyIgnored);
check('closing the window removes the link from the page', real.linkGoneAfterClose);
check('a late reply after the window closed shows nothing', real.lateReplyAfterCloseIgnored);
check('an empty proof is never sent', real.noEmptyProofSent);

console.log('Mutation proofs');
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'rha-'));
let n = 0;
const run = async (find, repl, probe) => {
    if (!src.includes(find)) { check('mutation anchor present: ' + find.slice(0, 30), false); return; }
    const root = path.join(tmp, 'm' + n++);
    fs.cpSync(JS, root, { recursive: true });
    fs.writeFileSync(path.join(root, 'modules', 'reset-help-admin.js'), src.replace(find, repl));
    const m = await import(url(path.join(root, 'modules', 'reset-help-admin.js')));
    check('mutation turns a row red: ' + probe, !(await probeOf(m, probe)));
};
async function probeOf(m, probe) {
    if (probe === 'action') return m.actionFor('church') === 'org_admin_member_reset_link';
    if (probe === 'both proofs') { const b = m.buildBody({ kind: 'site', userId: 1, password: 'p', emailCode: '1' }); return !('email_code' in b); }
    if (probe.startsWith('scenario:')) return (await scenario(m))[probe.slice(9)] === true;
    if (probe === 'refusal words') return m.outcomeWords(401, 'a').text === m.outcomeWords(401, 'b').text;
    return true;
}
await run("kind === 'church' ? ACTION_CHURCH", "kind === 'church' ? ACTION_SITE", 'action');
await run("if (password) body.password = password;\n    else if (emailCode) body.email_code = emailCode;", "if (password) body.password = password;\n    if (emailCode) body.email_code = emailCode;", 'both proofs');
await run("if (status === 401) return { kind: 'danger', text: 'That did not check out. Please try again.' };", "if (status === 401) return { kind: 'danger', text: 'That did not check out. Please try again.' + (reason || '') };", 'refusal words');
await run("if (current !== asked) return;   /* the window was closed or opened for someone else: show nothing */", "", 'scenario:lateReplyIgnored');
await run("const wipe = () => { linkBox.value = ''; ", "const wipe = () => { ", 'scenario:linkGoneAfterClose');
await run("        if (!pw.value && !code.value.trim()) {   /* nothing to prove with: ask, do not send */", "        if (false) {", 'scenario:noEmptyProofSent');
await run("        go.disabled = true;\n        go.setAttribute('aria-busy', 'true');", "        go.setAttribute('aria-busy', 'true');", 'scenario:oneRequest');
fs.rmSync(tmp, { recursive: true, force: true });

console.log(failures ? `\n${failures} FAILED` : '\nALL PASS');
process.exit(failures ? 1 : 0);