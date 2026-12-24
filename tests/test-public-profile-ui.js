/**
 * tests/test-public-profile-ui.js - the public profile page and its Settings card (#2300, plan phase W12)
 * =====================================================================================================
 *
 * ELI5
 * ----
 * Opens the REAL Settings card markup and the REAL module in a pretend browser and checks that:
 *   - the card stays hidden until the server says public profiles exist, then shows the person's own settings;
 *   - it starts OFF, and the set lists to show come from the server's list of the person's own view links;
 *   - saving sends only the allowed keys, with exactly the ticked set lists;
 *   - each refusal shows the right words, chosen by the HTTP status plus the `reason` word, never the server's
 *     sentence (rule #35); a handle equal to the sign-in username reveals the "use it anyway" tick;
 *   - the browser holds no copy of the handle rules or the reserved list (the server is the one judge);
 *   - the profile page sets the browser tab title from its own data attribute (no inline script, rule #30).
 *
 * MUTATIONS (recorded in the commit): send the handle when empty -> section 2 red; branch on the sentence
 * instead of the reason -> section 1 red; put a reserved word list in the module -> section 4 red.
 *
 * Usage: node tests/test-public-profile-ui.js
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

const settingsPhp = fs.readFileSync(path.join(PUB, 'includes', 'pages', 'settings.php'), 'utf8');
const cardHtml = (/<form id="public-profile-form"[\s\S]*?<\/form>/.exec(settingsPhp) || [''])[0].replace(/<\?=[\s\S]*?\?>/g, '');
const pageHtml = '<section class="page-profile" data-public-profile-page data-profile-name="Ruth Example"><h1>x</h1></section>';

const calls = [];
let script = () => ({ status: 200, body: {} });
function setup(html, { loggedIn = true } = {}) {
    const dom = new JSDOM('<!doctype html><html><head><title>Profile \u2014 iHymns</title></head><body>' + html + '</body></html>', { url: 'https://example.test/settings' });
    const { window } = dom;
    window.iHymnsApp = { userAuth: { isLoggedIn: () => loggedIn } };
    Object.assign(globalThis, { window, document: window.document, localStorage: window.localStorage, Headers: window.Headers, location: window.location, requestAnimationFrame: (f) => f() });
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, userAgent: 'test' }, configurable: true, writable: true });
    globalThis.fetch = async (input, init = {}) => {
        calls.push({ url: String(input), init });
        const r = script(String(input), init);
        if (r === 'offline') { throw new TypeError('offline'); }
        return { ok: r.status < 400, status: r.status, json: async () => r.body, text: async () => JSON.stringify(r.body), headers: new Map(), clone() { return this; } };
    };
    return window;
}
const M = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'public-profile.js')).href);
const tick = () => new Promise((r) => setTimeout(r, 30));

console.log('\n1. words chosen by status and reason\n');
check('handle_taken', /already taken/.test(M.saveMessageFor(409, 'handle_taken')));
check('handle_reserved', /not available/.test(M.saveMessageFor(400, 'handle_reserved')));
check('handle_is_username points at the tick box', /Tick the box/.test(M.saveMessageFor(409, 'handle_is_username')));
check('writes paused is told as paused, not as a failure of the handle', /paused/.test(M.saveMessageFor(409, 'account_writes_off_here')));
check('401 says sign in again', /signed in/.test(M.saveMessageFor(401, null)));
check('the same words for the same reason whatever the sentence', M.saveMessageFor(409, 'handle_taken') === M.saveMessageFor(409, 'handle_taken'));
check('an unknown reason gets the general words', /could not be saved/.test(M.saveMessageFor(500, 'whatever')));

console.log('\n2. the request body\n');
check('an empty handle is not sent', !('handle' in M.buildUpdateBody({ handle: '   ', isPublic: false, acceptUsername: false, shareIds: [] })));
check('only allowed keys are ever sent', Object.keys(M.buildUpdateBody({ handle: 'ruth', isPublic: true, acceptUsername: true, shareIds: ['a'], email: 'x', userId: 4 })).sort().join() === 'acceptUsername,handle,isPublic,shareIds');
check('acceptUsername is sent only when ticked', !('acceptUsername' in M.buildUpdateBody({ handle: 'ruth', isPublic: true, acceptUsername: false, shareIds: [] })));
check('the address is built from the handle', M.profilePath('a b') === '/profile/a%20b');

console.log('\n3. the Settings card\n');
check('the card was found in settings.php', cardHtml.includes('id="public-profile-on"'));
check('the card starts hidden and OFF (nothing public until switched on)', /d-none/.test(cardHtml.split('>')[0]) && !/id="public-profile-on"[^>]*checked/.test(cardHtml));
let win = setup(cardHtml);
const STATE = { available: true, handle: 'ruth', isPublic: false, hidden: false, hiddenReason: null, url: '/profile/ruth',
    links: [{ shareId: 'aa11bb22', name: 'Sunday', url: '/setlist/shared/aa11bb22', shown: true, songCount: 3 }, { shareId: 'cc33dd44', name: '', url: '/setlist/shared/cc33dd44', shown: false, songCount: 1 }] };
script = () => ({ status: 200, body: STATE });
M.bootPublicProfileCard();
await tick();
let card = win.document.querySelector('[data-public-profile-card]');
check('after the server answers, the card is shown', !card.classList.contains('d-none'));
check('the handle and the off switch come from the server', win.document.getElementById('public-profile-handle').value === 'ruth' && win.document.getElementById('public-profile-on').checked === false);
const boxes = Array.from(win.document.querySelectorAll('[data-public-profile-link]'));
check('one tick box per own view link, ticked as saved', boxes.length === 2 && boxes[0].checked && !boxes[1].checked && boxes[1].labels[0].textContent.startsWith('Untitled set list'));
check('the "no shared set lists" hint is hidden when there are links', win.document.getElementById('public-profile-links-none').classList.contains('d-none'));

calls.length = 0;
script = (url, init) => ({ status: 200, body: { ok: true, state: { ...STATE, isPublic: true } } });
win.document.getElementById('public-profile-on').checked = true;
boxes[1].checked = true;
card.dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await tick();
const post = calls.find((c) => c.url.includes('public_profile_update'));
const sent = post ? JSON.parse(post.init.body) : null;
check('saving sends one POST to the update action', !!post && post.init.method === 'POST');
check('...with exactly the ticked set lists and the switch', sent && sent.isPublic === true && sent.shareIds.join() === 'aa11bb22,cc33dd44' && sent.handle === 'ruth');
check('...and says it is saved', /Your page is on/.test(win.document.getElementById('public-profile-msg').textContent));

script = () => ({ status: 409, body: { reason: 'handle_is_username', error: 'any sentence' } });
card.dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await tick();
check('a handle equal to the username reveals the "use it anyway" tick and explains', !win.document.getElementById('public-profile-accept-wrap').classList.contains('d-none') && /Tick the box/.test(win.document.getElementById('public-profile-msg').textContent));
script = () => ({ status: 409, body: { reason: 'handle_taken', error: 'a completely different sentence' } });
card.dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await tick();
check('handle_taken shows its own words whatever the sentence', /already taken/.test(win.document.getElementById('public-profile-msg').textContent));
script = () => 'offline';
card.dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await tick();
check('offline gives a plain retry message', /offline/.test(win.document.getElementById('public-profile-msg').textContent));

win = setup(cardHtml, { loggedIn: false });
calls.length = 0;
M.bootPublicProfileCard();
await tick();
check('signed out: nothing is requested and the card stays hidden', calls.length === 0 && win.document.querySelector('[data-public-profile-card]').classList.contains('d-none'));
win = setup(cardHtml);
script = () => ({ status: 200, body: { available: false } });
M.bootPublicProfileCard();
await tick();
check('on a site where profiles are not switched on, the card stays hidden', win.document.querySelector('[data-public-profile-card]').classList.contains('d-none'));
win = setup(cardHtml);
script = () => ({ status: 200, body: { ...STATE, hidden: true, hiddenReason: 'Not suitable' } });
M.bootPublicProfileCard();
await tick();
check('an administrator hiding the page is told to the person with the reason', /hidden your page/.test(win.document.getElementById('public-profile-hidden').textContent) && /Not suitable/.test(win.document.getElementById('public-profile-hidden').textContent) && win.document.getElementById('public-profile-url').classList.contains('d-none'));

console.log('\n4. the page, and what the browser must not hold\n');
win = setup(pageHtml);
M.bootPublicProfilePage();
check('the tab title gets the person\'s name', win.document.title === 'Ruth Example \u2014 iHymns');
win = setup('<p>nothing</p>');
M.bootPublicProfilePage(); M.bootPublicProfileCard();
check('both entry points do nothing on any other page', win.document.title === 'Profile \u2014 iHymns');
const code = fs.readFileSync(path.join(PUB, 'js', 'modules', 'public-profile.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
check('no reserved-handle list or handle rules in the browser module', !/\b(moderator|postmaster|webmaster|noreply)\b/i.test(code) && !/\[a-z0-9/.test(code));
check('the module never reads the server\'s sentence (no .error branch)', !/\.error\b/.test(code));
const fragment = fs.readFileSync(path.join(PUB, 'includes', 'pages', 'profile.php'), 'utf8');
check('the page fragment carries no script (rule #30)', !/<script/i.test(fragment.replace(/<\?php[\s\S]*?\?>/g, '')));
const router = fs.readFileSync(path.join(PUB, 'js', 'modules', 'router.js'), 'utf8');
check('the router imports the module for the page and for Settings', /page === 'profile'[\s\S]{0,200}public-profile\.js[\s\S]{0,80}bootPublicProfilePage/.test(router) && /public-profile\.js'\)\s*\.then\(m => m\.bootPublicProfileCard/.test(router));


/* ---- the private "Report this page" form (W12 follow-up) ---- */
console.log('6. the private report form');
const reportForm = (/<details[^>]*data-profile-report[\s\S]*?<\/details>/.exec(fragment) || [''])[0].replace(/<\?php[\s\S]*?\?>/g, '').replace(/<\?=[\s\S]*?\?>/g, '');
const reportPage = '<section class="page-profile" data-public-profile-page data-profile-name="Ruth Example" data-profile-handle="ruth">' + reportForm.replace('<select class="form-select form-select-sm" id="profile-report-reason" required>', '<select class="form-select form-select-sm" id="profile-report-reason" required><option value="spam">Spam</option><option value="other">Other</option>') + '</section>';
check('the page carries the report form', reportForm.includes('data-profile-report-form'));
check('buildReportBody leaves empty optional fields out', JSON.stringify(M.buildReportBody({ handle: ' ruth ', reason: 'spam', note: ' ', replyEmail: '' })) === JSON.stringify({ handle: 'ruth', reason: 'spam' }));
check('buildReportBody keeps a note and an email', M.buildReportBody({ handle: 'ruth', reason: 'other', note: ' bad ', replyEmail: 'a@b.org' }).note === 'bad' && M.buildReportBody({ handle: 'ruth', reason: 'other', note: 'x', replyEmail: 'a@b.org' }).replyEmail === 'a@b.org');
check('refusals are worded by status plus reason word', M.reportMessageFor(400, 'reason_invalid') === 'Please choose a reason.' && /Too many/.test(M.reportMessageFor(429, 'rate_limited')) && /no longer available/.test(M.reportMessageFor(404, 'not_found')));
check('an unknown refusal falls back on the status, never the sentence', /Reload the page/.test(M.reportMessageFor(403, null)) && /could not be sent/.test(M.reportMessageFor(500, 'weird')));
calls.length = 0;
script = () => ({ status: 200, body: { ok: true } });
win = setup(reportPage);
M.bootPublicProfilePage();
win.document.querySelector('#profile-report-reason').value = 'spam';
win.document.querySelector('#profile-report-note').value = 'ad for pills';
win.document.querySelector('[data-profile-report-form]').dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await new Promise((r) => setTimeout(r, 50));
const sentReport = calls.find((c) => /action=public_profile_report($|[^\w])/.test(c.url));
check('submitting posts to public_profile_report with the page handle, reason and note', !!sentReport && sentReport.init.method === 'POST' && JSON.parse(sentReport.init.body).handle === 'ruth' && JSON.parse(sentReport.init.body).reason === 'spam' && JSON.parse(sentReport.init.body).note === 'ad for pills');
check('...and says thank you in the page', /Thank you/.test(win.document.querySelector('#profile-report-msg').textContent));
calls.length = 0;
script = () => ({ status: 429, body: { error: 'whatever', reason: 'rate_limited' } });
win = setup(reportPage);
M.bootPublicProfilePage();
win.document.querySelector('#profile-report-reason').value = 'spam';
win.document.querySelector('[data-profile-report-form]').dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await new Promise((r) => setTimeout(r, 50));
check('a 429 shows the rate-limit words, not the server sentence', /Too many reports/.test(win.document.querySelector('#profile-report-msg').textContent) && !/whatever/.test(win.document.querySelector('#profile-report-msg').textContent));
calls.length = 0;
win = setup(reportPage);
M.bootPublicProfilePage();
win.document.querySelector('#profile-report-reason').value = '';
win.document.querySelector('[data-profile-report-form]').dispatchEvent(new win.Event('submit', { cancelable: true, bubbles: true }));
await new Promise((r) => setTimeout(r, 20));
check('with no reason chosen nothing is sent', !calls.some((c) => /public_profile_report($|[^\w])/.test(c.url)));
check('the fragment no longer links to any public issue tracker', !/github\.com|Issues/.test(fragment.replace(/\/\*[\s\S]*?\*\//g, '')));

console.log(failures === 0 ? '\nALL PASS' : `\n${failures} FAILED`);
process.exit(failures === 0 ? 0 : 1);
