/**
 * tests/test-analytics-privacy.js — what analytics may see, and when it may run
 *
 * ELI5: runs the real rule book (js/utils/analytics-privacy.js) and the real analytics module against a
 * pretend browser, and reads index.php. It checks that search words and favourited songs are never sent,
 * that an address holding a secret is never sent, and that "Decline" stops every service.
 *
 * DETAIL: the privacy page promises all of this (tests/php/test-privacy-page-promises.php section 14 ties
 * the words down). The list of services is read from index.php, not typed: every script block that names an
 * outside analytics address must ask the rule book first.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb/public_html');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

let failures = 0;
const check = (label, ok) => { console.log(`  ${ok ? '✔' : '❌'} ${label}`); if (!ok) failures++; };

/* ---- a pretend browser, with the real rule book loaded into it ---- */
const store = new Map();
const sent = [];
const listeners = [];
let reloaded = 0;
globalThis.localStorage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, String(v)) };
globalThis.window = {
    localStorage: globalThis.localStorage,
    location: { href: 'https://ihymns.app/', origin: 'https://ihymns.app', reload: () => { reloaded++; } },
    document: { referrer: '' },
    addEventListener: (type, fn) => { listeners.push([type, fn]); },
    removeEventListener() {},
    gtag: (...a) => sent.push(a),
    plausible: (...a) => sent.push(a),
    clarity: (...a) => sent.push(a),
};
new Function('window', read('js/utils/analytics-privacy.js'))(globalThis.window);
const rules = window.iHymnsAnalyticsPrivacy;
const { Analytics } = await import(path.join(root, 'js/modules/analytics.js'));
const { STORAGE_ANALYTICS_CONSENT } = await import(path.join(root, 'js/constants.js'));

console.log('Secret addresses');
const TOKEN = 'Ab3'.repeat(14) + 'x';
for (const address of [`/setlist/shared/${TOKEN}`, `/setlist/shared%2F${TOKEN}`, `https://ihymns.app/setlist//shared/${TOKEN}`,
    `/setlists/shared/${TOKEN}`, `/login?token=${TOKEN}`, `/?reset_token=${TOKEN}`, `/login#reset_token=${TOKEN}`, `/?svc_code=ABC123`, '/search?q=grace']) {
    check(`secret: ${address.slice(0, 34)}`, rules.isSecret(address) && !rules.safeAddress(address).includes(TOKEN)
        && !/token=|q=|svc_code=/.test(rules.safeAddress(address)));
}
for (const address of ['/', '/song/CP-0001', '/setlist', '/?utm_source=news', '/settings#settings-privacy']) {
    check(`not secret: ${address}`, !rules.isSecret(address));
}

console.log('When a service may load');
const consentKey = STORAGE_ANALYTICS_CONSENT;
check('no answer yet: nothing loads', !rules.allows(false));
check('Do Not Track, no answer: the limited mode loads', rules.allows(true));
store.set(consentKey, 'denied');
check('Decline: nothing loads', !rules.allows(false));
check('Decline beats Do Not Track', !rules.allows(true));
store.set(consentKey, 'granted');
check('Accept: loads (same storage key as constants.js)', rules.allows(false));
window.location.href = `https://ihymns.app/setlist/shared/${TOKEN}`;
check('nothing loads on a secret address', !rules.allows(false));
window.location.href = 'https://ihymns.app/';
window.document.referrer = `https://ihymns.app/setlist/shared/${TOKEN}`;
check('nothing loads when we came from a secret address', !rules.allows(false));
window.document.referrer = '';
check('before a service loads, no full page load is needed', !rules.mustReload(`/setlist/shared/${TOKEN}`));
rules.markLoaded();
check('with a service loaded, a secret address needs a full page load', rules.mustReload(`/setlist/shared/${TOKEN}`) && !rules.mustReload('/songbooks'));
window.location.href = `https://ihymns.app/setlist/shared/${TOKEN}`;
let stopped = 0;
listeners.filter(([t]) => t === 'popstate').forEach(([, fn]) => fn({ stopImmediatePropagation: () => stopped++ }));
check('Back onto a secret address reloads and stops the other listeners', reloaded === 1 && stopped === 1);
window.location.href = 'https://ihymns.app/';

console.log('What the events carry');
const beacons = [];
Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { doNotTrack: null, sendBeacon: (u, b) => { beacons.push(b); return true; } } });
const analytics = new Analytics({ config: { analytics: { custom_endpoint: '/collect' } } });
const everything = async () => JSON.stringify(sent) + (await Promise.all(beacons.map((b) => b.text()))).join();
store.set(consentKey, 'granted');
analytics.trackSearch('my private words', 3);
analytics.trackSetlistAction('share', TOKEN);
analytics.trackPageView(`/setlist/shared/${TOKEN}?x=secretvalue`, 'Set list');
let out = await everything();
check('events were sent', sent.length > 0 && beacons.length > 0);
check('never the search words', !out.includes('my private words'));
check('never a set-list secret or an address option', !out.includes(TOKEN) && !out.includes('secretvalue'));
sent.length = 0; beacons.length = 0;
store.set(consentKey, 'denied');
analytics.trackSearch('x', 1);
analytics.trackPageView('/songbooks', 'Songbooks');
analytics.trackEngagement();
check('after Decline nothing at all is sent', sent.length === 0 && beacons.length === 0);

console.log('Favourites send nothing at all (an event carries the page address, which names the song)');
const jsFiles = fs.readdirSync(path.join(root, 'js'), { recursive: true }).filter((f) => String(f).endsWith('.js'));
const senders = jsFiles.filter((f) => /trackFavou?rite|trackEvent\(\s*'favou?rite/.test(read(`js/${f}`).replace(/\/\*[\s\S]*?\*\//g, '')));
check(`no script sends a favourite event (${jsFiles.length} files read)`, jsFiles.length > 20 && senders.length === 0);

console.log('index.php: every service asks first');
const index = read('index.php').replace(/<!--[\s\S]*?-->/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
const head = index.slice(0, index.indexOf('</head>'));
const HOSTS = /googletagmanager\.com\/gtag|plausible\.io\/js|clarity\.ms\/tag|usefathom\.com\/script|matomo\.js/;
const loaders = (head.match(/<script\b[\s\S]*?<\/script>/g) || []).filter((s) => HOSTS.test(s));
check(`found the loaders (${loaders.length})`, loaders.length >= 5);
loaders.forEach((s) => {
    const name = s.match(HOSTS)[0];
    check(`${name} asks before loading`, /privacy\.allows\(/.test(s) && s.indexOf('privacy.allows(') < s.search(HOSTS) && /privacy\.markLoaded\(\)/.test(s));
});
check('no outside analytics file is loaded by a plain tag', !/<script\b[^>]*\ssrc="[^"]*(plausible|usefathom|clarity|googletagmanager|matomo)/.test(head));
check('the rule book is written into the page before the first loader',
    head.indexOf('analytics-privacy.js') > -1 && head.indexOf('analytics-privacy.js') < head.search(HOSTS));
const matomo = loaders.find((s) => s.includes('matomo.js')) || '';
const cookiesOff = matomo.indexOf("['disableCookies']");
check('Matomo under Do Not Track sets no cookies, asked before the first page view',
    cookiesOff > matomo.indexOf('USER_DNT): ?>') && cookiesOff > -1 && cookiesOff < matomo.indexOf("['trackPageView']"));
const router = read('js/modules/router.js');
check('the router does a full page load into a secret address before changing it',
    router.indexOf('mustReload(path)') > -1 && router.indexOf('mustReload(path)') < router.indexOf('pushState(_state'));

console.log(failures ? `analytics-privacy: ${failures} check(s) failed.` : 'analytics-privacy: all checks passed.');
process.exit(failures ? 1 : 0);
