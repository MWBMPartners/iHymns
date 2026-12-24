/**
 * tests/test-auth-window.js - the sign-in window (#2300, plan phase W2)
 * =====================================================================
 *
 * ELI5
 * ----
 * Opens the REAL sign-in window (js/modules/auth-window.js with the real UserAuth) in a pretend browser and checks:
 *   - "Forgot password?" is always on the Sign in screen, even when emailed-code sign-in is on;
 *   - Create account says what you get, marks email required and says why, and shows the same message whether the
 *     server's sentence changes or not (it listens to the HTTP status and the `reason` word);
 *   - "Email me a link" always shows the one same sentence, and there is no box to paste a code anywhere;
 *   - the emailed link (`?reset_token=`) opens a "Choose a new password" screen; a bad link says so and offers a new one;
 *   - the other ways to sign in come from ONE list: adding one entry adds one button, nothing else changes;
 *   - nothing in the window or the sign-in code lets a SIGNula.id button show today.
 *
 * Detailed (rule #34: lists come from the tree; rule #35: words agree by a mechanism; rule #33: the link name is a contract)
 *  1. SOURCE: no `role="button"` text controls (every control is a real <button>/<a>); no token field; the choices markup
 *     is built from AUTH_SIGN_IN_CHOICES only; the window never compares a server sentence (no `.error ===`, `.includes(`
 *     or regex test on `result.error` / `data.error`); every reason word the window reads is a word api.php sends;
 *     AUTH_FORGOT_REPLY equals the sentence api.php returns; the link parameter the server puts in the email
 *     (derived from api.php) equals AUTH_RESET_PARAM and user-auth.js reads it through that constant.
 *  2. BEHAVIOUR: jsdom plus the real UserAuth and a scripted fetch.
 *  MUTATIONS (recorded in the commit): hide the forgot button when email sign-in is on -> section 2 red; make create
 *  skip the email check -> red; branch on the sentence -> section 1 red; change AUTH_RESET_PARAM -> red; add a hard-coded
 *  provider button in the markup -> red; show the forgot reply from the server's text -> red.
 *
 * Usage: node tests/test-auth-window.js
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
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail));
    if (!cond) failures++;
};
const stripJs = (src) => src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

const winSrcRaw = fs.readFileSync(path.join(MODULES, 'auth-window.js'), 'utf8');
const winSrc = stripJs(winSrcRaw);
const uaSrc = stripJs(fs.readFileSync(path.join(MODULES, 'user-auth.js'), 'utf8'));
const apiSrc = fs.readFileSync(path.join(PUB, 'api.php'), 'utf8');
const signupSrc = fs.readFileSync(path.join(PUB, 'includes', 'account_signup.php'), 'utf8');
const W = await import(url(path.join(MODULES, 'auth-window.js')));

console.log('\n1. the source\n');
check('no text pretending to be a button (role="button")', !/role=["']button["']/.test(winSrc));
check('every data-go control is a real <button>', [...winSrc.matchAll(/<(\w+)[^>]*data-go=/g)].length >= 6 && [...winSrc.matchAll(/<(\w+)[^>]*data-go=/g)].every((m) => m[1] === 'button'));
check('there is no paste-a-token field', !/reset-token|Paste the reset|name=["']token["']|id=["'][^"']*token/i.test(winSrc));
check('the extra ways in are drawn only from AUTH_SIGN_IN_CHOICES (no hard-coded provider button in the markup)',
    !/Sign in with Apple|SIGNula|btn-dark/.test(winSrc.replace(/export const AUTH_SIGN_IN_CHOICES[\s\S]*?\n\];/, '')));
check('the window never reads a server sentence to decide anything (no comparing or matching result.error / data.error)',
    !/(result|data|r|res)\.error\s*(===|!==|==|!=)/.test(winSrc) && !/(result|data|r|res)\.error\.(includes|startsWith|match|test|indexOf)/.test(winSrc) && !/\.test\(\s*(result|data|r|res)\.error/.test(winSrc));
{
    const reasons = [...winSrc.matchAll(/export const AUTH_REASON_\w+\s*=\s*'([a-z_]+)'/g)].map((m) => m[1]);
    check('the window reads exactly the three reason words it exports (email_required, reset_link_invalid, password_length)',
        JSON.stringify(reasons.sort()) === JSON.stringify(['email_required', 'password_length', 'reset_link_invalid']), reasons.join(','));
    const phpWord = (signupSrc.match(/ACCOUNT_SIGNUP_REASON_EMAIL_REQUIRED\s*=\s*'([a-z_]+)'/) || [])[1];
    check('email_required: the server constant equals the window word (rule #35)', phpWord === W.AUTH_REASON_EMAIL_REQUIRED, `${phpWord} vs ${W.AUTH_REASON_EMAIL_REQUIRED}`);
    const resetCase = apiSrc.slice(apiSrc.indexOf("case 'auth_reset_password':"), apiSrc.indexOf("case 'auth_verify_email':"));
    check('reset_link_invalid is sent by auth_reset_password', resetCase.includes(`'reason' => '${W.AUTH_REASON_RESET_LINK_INVALID}'`));
    check('password_length is sent by auth_reset_password', resetCase.includes(`'reason' => '${W.AUTH_REASON_PASSWORD_LENGTH}'`));
}
{
    const m = apiSrc.match(/function apiForgotPasswordGenericResponse\(\)[\s\S]*?'message' => '([^']+)'/);
    check('the forgot reply is the very sentence api.php returns (kept equal by this guard)', !!m && m[1] === W.AUTH_FORGOT_REPLY, m ? m[1] : 'not found');
}
{
    const link = apiSrc.match(/\/login\?([a-z_]+)=' \. rawurlencode\(\(string\)\$result\['token'\]\)/);
    check('the emailed link names its parameter (derived from api.php)', !!link, 'link line not found');
    check('the window exports that same parameter name (rule #33)', !!link && link[1] === W.AUTH_RESET_PARAM, link ? `${link[1]} vs ${W.AUTH_RESET_PARAM}` : '');
    check('user-auth.js reads the emailed parameter through the constant and strips it from the address bar',
        /params\.get\(AUTH_RESET_PARAM\)/.test(uaSrc) && /\[\s*'token',\s*AUTH_RESET_PARAM,\s*'verify_token'\s*\]/.test(uaSrc));
}
check('the window is no longer built inside user-auth.js (no inline modal markup left there)', !/auth-forgot-section|auth-reset-token|Send Reset Token/.test(uaSrc));
check('no SIGNula.id button is offered today (no such entry in the list)', !W.AUTH_SIGN_IN_CHOICES.some((c) => /signula/i.test(c.id + c.label)));
check('every choice names an id, a label and the screens it appears on', W.AUTH_SIGN_IN_CHOICES.every((c) => c.id && c.label && Array.isArray(c.screens) && (c.screen || typeof c.run === 'function')));

console.log('\n2. the window in a browser\n');

class FakeModal { constructor() {} show() {} hide() { this.hidden = true; } }

async function world({ status = {}, handlers = {}, search = '' } = {}) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/login' + search });
    const { window } = dom;
    Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, CustomEvent: window.CustomEvent, Event: window.Event, HTMLElement: window.HTMLElement });
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, userAgent: 'test' }, configurable: true, writable: true });
    globalThis.bootstrap = { Modal: FakeModal };
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    const calls = [];
    globalThis.fetch = async (input, init = {}) => {
        const u = new URL(String(input), 'https://example.test/');
        const action = u.searchParams.get('action');
        const body = init.body ? JSON.parse(init.body) : null;
        calls.push({ action, body });
        if (action === 'app_status') return new Response(JSON.stringify({ emailLoginEnabled: true, ...status }), { status: 200, headers: { 'Content-Type': 'application/json' } });
        const h = handlers[action];
        const r = h ? h(body) : { status: 200, body: { ok: true } };
        return new Response(JSON.stringify(r.body), { status: r.status, headers: { 'Content-Type': 'application/json' } });
    };
    const { UserAuth } = await import(url(path.join(MODULES, 'user-auth.js')) + '?t=' + Math.random());
    const app = { config: { apiUrl: '/api' }, syncStorage() {}, toasts: [], showToast(m) { this.toasts.push(m); } };
    app.userAuth = new UserAuth(app);
    return { window, app, auth: app.userAuth, calls };
}
const tick = (ms = 80) => new Promise((r) => setTimeout(r, ms));
const visible = (el) => { for (let n = el; n && n.nodeType === 1; n = n.parentElement) { if (n.hidden || n.classList.contains('d-none') || n.style.display === 'none') return false; } return true; };
const sectionOf = (w, name) => w.document.querySelector(`section[data-screen="${name}"]`);
const shown = (w) => [...w.document.querySelectorAll('section[data-screen]')].filter((s) => !s.hidden).map((s) => s.dataset.screen);
const buttonByText = (root, re) => [...root.querySelectorAll('button')].find((b) => re.test(b.textContent));
const submit = (w, id) => w.document.getElementById(id).dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));

{
    const { window, auth } = await world({ status: { emailLoginEnabled: true, appleWebLoginEnabled: true, appleSiwaServicesId: 'x' } });
    auth.showAuthModal('login');
    await tick();
    check('opens on the Sign in screen only', JSON.stringify(shown(window)) === '["signin"]');
    const forgot = buttonByText(sectionOf(window, 'signin'), /Forgot password\?/);
    check('"Forgot password?" is a real button on the Sign in screen and is visible even though emailed-code sign-in is on', !!forgot && forgot.type === 'button' && visible(forgot));
    const choices = [...sectionOf(window, 'signin').querySelectorAll('[data-choice]')].map((b) => b.dataset.choice);
    check('the extra ways in shown are the ones in the list that are switched on (Apple, emailed code)', JSON.stringify(choices) === '["apple","email-code"]', choices.join(','));
    check('the password form is still shown (emailed code is an extra choice, not the main one)', visible(window.document.getElementById('auth-signin-form')));
    check('no SIGNula.id button', !/signula/i.test(window.document.body.textContent));
}
{
    const { window, auth } = await world({ status: { emailLoginEnabled: false, appleWebLoginEnabled: false } });
    auth.showAuthModal('login');
    await tick();
    const choices = [...window.document.querySelectorAll('[data-choice]')].map((b) => b.dataset.choice);
    check('with both switched off no extra way in is offered, and Forgot password? is still there', choices.length === 0 && visible(buttonByText(sectionOf(window, 'signin'), /Forgot password\?/)));
}
{
    const extra = { id: 'signula-test', label: 'Continue with SIGNula.id (test)', icon: 'fa-solid fa-id-card', btnClass: 'btn-outline-primary', screens: ['signin'], available: () => true, run: async () => ({ success: false, error: 'nope' }) };
    W.AUTH_SIGN_IN_CHOICES.push(extra);
    const { window, auth } = await world({ status: { emailLoginEnabled: false } });
    auth.showAuthModal('login');
    await tick();
    const ids = [...sectionOf(window, 'signin').querySelectorAll('[data-choice]')].map((b) => b.dataset.choice);
    W.AUTH_SIGN_IN_CHOICES.pop();
    check('ONE more entry in the list adds ONE button (the later SIGNula.id button is that small)', JSON.stringify(ids) === '["signula-test"]', ids.join(','));
}
{
    const { window, auth, calls } = await world();
    auth.showAuthModal('login');
    await tick();
    buttonByText(sectionOf(window, 'signin'), /Create one/).click();
    check('"Create one" opens the Create account screen on its own', JSON.stringify(shown(window)) === '["create"]' && /Create account/.test(window.document.getElementById('auth-modal-title').textContent));
    const sec = sectionOf(window, 'create');
    check('it says what you get', /What you get/.test(sec.textContent) && /set lists/.test(sec.textContent));
    const email = window.document.getElementById('auth-create-email');
    check('the email box is required, and says why', email.required && /email you a link if you forget your password/.test(sec.textContent));
    check('the old "(optional)" wording is gone', !/optional/i.test(sec.textContent));
    window.document.getElementById('auth-create-username').value = 'ann';
    window.document.getElementById('auth-create-password').value = 'longenough1';
    submit(window, 'auth-create-form');
    await tick();
    check('no email: nothing is sent, the box is marked and the reason is shown', !calls.some((c) => c.action === 'auth_register') && email.classList.contains('is-invalid') && /email address/.test(window.document.getElementById('auth-create-email-error').textContent));
}
{
    /* the server answers 400 + email_required in a different sentence: still the email message (status + reason, not prose) */
    const { window, auth, calls } = await world({ handlers: { auth_register: () => ({ status: 400, body: { error: 'Some other wording entirely.', reason: 'email_required' } }) } });
    auth.showAuthModal('register');
    await tick();
    window.document.getElementById('auth-create-username').value = 'ann';
    window.document.getElementById('auth-create-password').value = 'longenough1';
    window.document.getElementById('auth-create-email').value = 'ann@example.test';
    submit(window, 'auth-create-form');
    await tick(200);
    check('a 400 with reason email_required marks the email box whatever the server sentence says', calls.some((c) => c.action === 'auth_register' && c.body.email === 'ann@example.test') && window.document.getElementById('auth-create-email').classList.contains('is-invalid'));
}
{
    const { window, auth } = await world({ handlers: { auth_register: () => ({ status: 400, body: { error: 'Please give an email address, so we can help if you forget your password.', reason: 'something_else' } }) } });
    auth.showAuthModal('register');
    await tick();
    window.document.getElementById('auth-create-username').value = 'ann';
    window.document.getElementById('auth-create-password').value = 'longenough1';
    window.document.getElementById('auth-create-email').value = 'ann@example.test';
    submit(window, 'auth-create-form');
    await tick(200);
    check('the same sentence with a different reason word is NOT treated as email_required (it is not read)', !window.document.getElementById('auth-create-email').classList.contains('is-invalid') && !window.document.getElementById('auth-error').classList.contains('d-none'));
}
{
    const sentences = ['A', 'If an account exists with that username or email, a reset link has been generated.', ''];
    for (const text of sentences) {
        const { window, auth, calls } = await world({ handlers: { auth_forgot_password: () => ({ status: 200, body: { ok: true, message: text } }) } });
        auth.showAuthModal('login');
        await tick();
        buttonByText(sectionOf(window, 'signin'), /Forgot password\?/).click();
        check('Forgot password? opens its own screen with an "Email me a link" button', JSON.stringify(shown(window)) === '["forgot"]' && !!buttonByText(sectionOf(window, 'forgot'), /Email me a link/));
        window.document.getElementById('auth-forgot-username').value = 'ann';
        submit(window, 'auth-forgot-form');
        await tick(200);
        check(`the answer is always the one sentence (server said "${text.slice(0, 20)}")`, window.document.getElementById('auth-notice').textContent === W.AUTH_FORGOT_REPLY && calls.some((c) => c.action === 'auth_forgot_password' && c.body.username === 'ann'));
    }
    const { window, auth } = await world();
    auth.showAuthModal('forgot');
    await tick();
    check('no text box on the forgot screen except the one for a username or email', [...sectionOf(window, 'forgot').querySelectorAll('input')].length === 1);
}
{
    const { window, auth, calls } = await world({ search: '?reset_token=abc123def', handlers: { auth_reset_password: () => ({ status: 200, body: { ok: true } }) } });
    await auth._consumeAuthUrlParams();
    await tick(120);
    check('the emailed link opens the "Choose a new password" screen', JSON.stringify(shown(window)) === '["reset"]' && /Choose a new password/.test(window.document.getElementById('auth-modal-title').textContent));
    check('the link is scrubbed from the address bar', !window.location.search.includes('reset_token'));
    check('the screen has one password box and no token box', [...sectionOf(window, 'reset').querySelectorAll('input')].length === 1 && !/abc123def/.test(window.document.body.innerHTML));
    window.document.getElementById('auth-reset-password').value = 'a-new-password';
    submit(window, 'auth-reset-form');
    await tick(200);
    const sent = calls.find((c) => c.action === 'auth_reset_password');
    check('it sends the link\'s token with the new password', !!sent && sent.body.token === 'abc123def' && sent.body.password === 'a-new-password');
    check('on success it returns to Sign in and says the password changed', JSON.stringify(shown(window)) === '["signin"]' && /password is changed/.test(window.document.getElementById('auth-notice').textContent));
}
{
    const { window, auth } = await world({ handlers: { auth_reset_password: () => ({ status: 400, body: { error: 'Invalid or expired reset token.', reason: 'reset_link_invalid' } }) } });
    auth.showAuthModal('reset', { resetToken: 'old' });
    await tick();
    window.document.getElementById('auth-reset-password').value = 'a-new-password';
    submit(window, 'auth-reset-form');
    await tick(200);
    check('an old or used link says so and offers to email a new one', JSON.stringify(shown(window)) === '["forgot"]' && /expired or has already been used/.test(window.document.getElementById('auth-error').textContent));
}
{
    const { window, auth } = await world({ handlers: { auth_reset_password: () => ({ status: 400, body: { error: 'x', reason: 'password_length' } }) } });
    auth.showAuthModal('reset', { resetToken: 'tok' });
    await tick();
    window.document.getElementById('auth-reset-password').value = 'a-new-password';
    submit(window, 'auth-reset-form');
    await tick(200);
    check('a password-length refusal stays on the screen and asks for a different one', JSON.stringify(shown(window)) === '["reset"]' && /between 8 and 128/.test(window.document.getElementById('auth-error').textContent));
}
{
    const { window, auth } = await world({ handlers: { auth_forgot_password: () => ({ status: 429, body: { error: 'Too many', reason: 'rate' } }) } });
    auth.showAuthModal('forgot');
    await tick();
    window.document.getElementById('auth-forgot-username').value = 'ann';
    submit(window, 'auth-forgot-form');
    await tick(200);
    check('a real "too many requests" (429) is shown as such, not as the always-same reply', /Too many requests/.test(window.document.getElementById('auth-error').textContent) && window.document.getElementById('auth-notice').classList.contains('d-none'));
}

console.log(failures ? `\n${failures} check(s) FAILED` : '\nAll sign-in window checks passed.');
process.exit(failures ? 1 : 0);
