/**
 * tests/test-account-security-page.js - the "This wasn't me" page (#2300, plan phase W4)
 * =====================================================================================
 *
 * ELI5
 * ----
 * Opens the REAL page markup and the REAL module in a pretend browser and checks that:
 *   - opening the page sends nothing at all (mail scanners open links by themselves);
 *   - an incomplete link shows a message and no button;
 *   - pressing the button sends exactly one POST with the link's token and nothing else;
 *   - each answer (secured, expired, too many tries, offline) shows the right words, chosen by the
 *     HTTP status plus the `reason` word, never by the server's sentence (rule #35);
 *   - the words never describe a weakness.
 *
 * MUTATIONS (recorded in the commit): send the request on load -> section 2 red; branch on the
 * sentence instead of the reason -> section 3 red; add a banned word to a message -> section 4 red.
 *
 * Usage: node tests/test-account-security-page.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PUB = path.join(__dirname, '..', 'appWeb', 'public_html');
let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail));
    if (!cond) failures++;
};

const fragment = fs.readFileSync(path.join(PUB, 'includes', 'pages', 'account-security.php'), 'utf8').split('?>').slice(1).join('?>');
const TOKEN = 'ab'.repeat(32);

const calls = [];
let script = () => ({ status: 200, body: {} });
function setup(search) {
    const dom = new JSDOM('<!doctype html><html><body>' + fragment + '</body></html>', { url: 'https://example.test/account-security' + search });
    const { window } = dom;
    Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, Headers: window.Headers });
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, userAgent: 'test' }, configurable: true, writable: true });
    globalThis.fetch = async (input, init = {}) => {
        calls.push({ url: String(input), init });
        const r = script(init);
        if (r === 'offline') { throw new TypeError('offline'); }
        return { ok: r.status < 400, status: r.status, json: async () => r.body, text: async () => JSON.stringify(r.body), headers: new Map() };
    };
    return window;
}
const M = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'account-security.js')).href);
const tick = () => new Promise((r) => setTimeout(r, 20));

console.log('\n1. words chosen by status and reason\n');
const secured = M.describeAnswer(200, { ok: true, reason: 'secured', email_restored: true, deletion_cancelled: false, reset_link_sent: true });
check('secured says signed out, email put back, new-password link emailed', secured.ok && /signed out everywhere/.test(secured.text) && /earlier email address/.test(secured.text) && /emailed you a link/.test(secured.text));
check('secured without a link tells them what to do instead', /Forgot password/.test(M.describeAnswer(200, { reason: 'secured' }).text));
check('410 + link_unusable says expired or used', /expired or has already been used/.test(M.describeAnswer(410, { reason: 'link_unusable' }).text));
check('429 + rate_limited says wait', /wait/.test(M.describeAnswer(429, { reason: 'rate_limited' }).text));
check('400 + link_invalid says the link is incomplete', /not complete/.test(M.describeAnswer(400, { reason: 'link_invalid' }).text));
check('the sentence is never read: a different error sentence gives the same words', M.describeAnswer(410, { reason: 'link_unusable', error: 'x' }).text === M.describeAnswer(410, { reason: 'link_unusable', error: 'y' }).text);
check('a known status with the wrong reason does not pass as success', !M.describeAnswer(200, { reason: 'link_unusable' }).ok);

console.log('\n2. opening the page changes nothing\n');
let win = setup('?token=' + TOKEN);
M.bootAccountSecurityPage();
await tick();
check('no request is sent when the page opens', calls.length === 0);
check('the button is there and enabled', !!win.document.querySelector('[data-account-security-button]') && !win.document.querySelector('[data-account-security-button]').disabled);

console.log('\n3. pressing the button\n');
script = () => ({ status: 200, body: { ok: true, reason: 'secured', signed_out: true, email_restored: false, deletion_cancelled: false, reset_link_sent: true } });
win.document.querySelector('[data-account-security-button]').click();
await tick();
check('exactly one POST is sent', calls.length === 1 && calls[0].init.method === 'POST');
check('it goes to the report action with only the token', /action=account_security_report/.test(calls[0].url) && JSON.parse(calls[0].init.body).token === TOKEN && Object.keys(JSON.parse(calls[0].init.body)).join() === 'token');
check('it carries the same-origin marker header', new win.Headers(calls[0].init.headers).get('X-Requested-With') === 'XMLHttpRequest');
check('the result is shown in the polite area and the button goes away', /secured/.test(win.document.querySelector('[data-account-security-result]').textContent) && win.document.querySelector('[data-account-security-button]').classList.contains('d-none'));

calls.length = 0;
win = setup('?token=' + TOKEN);
M.bootAccountSecurityPage();
script = () => ({ status: 410, body: { error: 'whatever', reason: 'link_unusable' } });
win.document.querySelector('[data-account-security-button]').click();
await tick();
check('an expired link is explained and the button stays usable', /expired or has already been used/.test(win.document.querySelector('[data-account-security-result]').textContent) && !win.document.querySelector('[data-account-security-button]').disabled);

calls.length = 0;
win = setup('?token=' + TOKEN);
M.bootAccountSecurityPage();
script = () => 'offline';
win.document.querySelector('[data-account-security-button]').click();
await tick();
check('offline gives a plain retry message', /try again/.test(win.document.querySelector('[data-account-security-result]').textContent));

calls.length = 0;
win = setup('?token=nope');
M.bootAccountSecurityPage();
await tick();
check('an incomplete link shows a message and hides the button area', !win.document.querySelector('[data-account-security-unusable]').classList.contains('d-none') && win.document.querySelector('[data-account-security-ready]').classList.contains('d-none') && calls.length === 0);

console.log('\n4. neutral wording\n');
const banned = ['vulnerab', 'exploit', 'weakness', 'flaw', 'loophole', 'insecure', 'hacked', 'attacker', 'hijack', 'breach', 'bug', 'fault', 'defect'];
const code = fs.readFileSync(path.join(PUB, 'js', 'modules', 'account-security.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '').toLowerCase();
const hit = banned.find((b) => new RegExp('\\b' + b).test(code));
check('no weakness word in the module text', !hit, hit || '');
check('no weakness word in the page text', !banned.find((b) => new RegExp('\\b' + b).test(fragment.toLowerCase())));

console.log(failures === 0 ? '\nALL PASS' : `\n${failures} FAILED`);
process.exit(failures === 0 ? 0 : 1);
