/**
 * tests/test-venue-place-pick.js — the venue address picker copies the pick into the venue (#2423, D-139)
 *
 * ELI5: a church admin cannot write to the shared places list, so picking an address used to be silently lost.
 * Now the pick fills the venue's own address boxes and map pin, makes NO save call, and says so in words when
 * a result has no map position.
 *
 * Also reads manage/venues.php (the tree) to prove BOTH forms (manual + guided set-up) use the picker and that
 * neither sends a place id any more; the guided set-up must send the pin to org_admin_venue_save.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');
let failures = 0;
function assert(c, l) { if (c) { console.log('  PASS  ' + l); } else { failures++; console.log('  FAIL  ' + l); } }
const flush = (ms) => new Promise((r) => setTimeout(r, ms == null ? 15 : ms));

const html = '<!doctype html><body><input id="p"><input id="a"><input id="c"><input id="pc"><input id="cc"><input id="lat"><input id="lng"><div id="err" hidden></div></body>';
const dom = new JSDOM(html, { runScripts: 'dangerously', url: 'https://example.test/manage/venues.php' });
const { window } = dom;
const CANDS = [
    { display_name: 'High St, Leeds', lat: 53.8008, lon: -1.5491, type: 'house', address: { house_number: '1', road: 'High Street', city: 'Leeds', postcode: 'LS1 1AA', country_code: 'gb' } },
    { display_name: 'Nowhere', lat: null, lon: null, type: 'city', address: { city: 'Nowhere' } },
];
const calls = [];
window.fetch = async (url, opts) => {
    const u = new window.URL(String(url), window.location.href);
    calls.push({ action: u.searchParams.get('action'), method: (opts && opts.method) || 'GET' });
    if (u.searchParams.get('action') === 'search') { return { ok: true, json: async () => ({ results: CANDS }) }; }
    return { ok: false, status: 403, json: async () => ({}) };
};
for (const f of ['js/modules/place-search.js', 'js/modules/venue-place-pick.js']) {
    const s = window.document.createElement('script');
    s.textContent = read(f);
    window.document.head.appendChild(s);
}
const $ = (id) => window.document.getElementById(id);
const input = $('p');
window.iHymnsVenuePlacePick.attach(input, {
    fields: { address: $('a'), city: $('c'), postcode: $('pc'), country: $('cc'), lat: $('lat'), lng: $('lng') },
    errorEl: $('err'),
});

let q = 0;
async function search() {
    input.value = 'High' + 'x'.repeat(++q);
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush(700);
}

console.log('\n--- a good pick ---');
await search();
input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
await flush();
assert($('a').value === '1 High Street' && $('c').value === 'Leeds' && $('pc').value === 'LS1 1AA' && $('cc').value === 'GB', 'the pick fills the venue address fields');
assert($('lat').value === '53.8008' && $('lng').value === '-1.5491', 'the pick fills latitude and longitude');
assert(!calls.some((c) => c.action === 'upsert' || c.method === 'POST'), 'NO upsert / write call is made');

console.log('\n--- a pick with no map position ---');
await search();
input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
await flush();
assert(!$('err').hidden && /no map position/i.test($('err').textContent), 'a visible message says the result has no map position');
assert(!calls.some((c) => c.action === 'upsert' || c.method === 'POST'), 'still no write call');

console.log('\n--- pure mapper ---');
const m = window.iHymnsVenuePlacePick.venueFieldsFromCandidate;
assert(m({ lat: 95, lon: 0, address: {} }) === null, 'an out-of-range latitude is refused');
assert(m({ lat: 10, lon: 200, address: {} }) === null, 'an out-of-range longitude is refused');
assert(m(null) === null, 'no candidate is refused');

console.log('\n--- venues.php wiring (from the tree) ---');
const page = read('manage/venues.php').replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '');
assert(page.includes("iHymnsVenuePlacePick.attach(document.getElementById('v-place')"), 'the manual venue form uses the venue picker');
assert(page.includes("iHymnsVenuePlacePick.attach(placeInput"), 'the guided set-up uses the venue picker');
assert(!/iHymnsPlaceSearch\.attach/.test(page), 'venues.php no longer attaches the upsert-mode picker');
assert(!/v-place-id|svcwiz-place-id|body\.place_id/.test(page), 'neither form sends a shared place id');
assert(/body\.latitude\s*=/.test(page) && /body\.longitude\s*=/.test(page) && /body\.address_line\s*=/.test(page), 'the guided set-up sends the address and map pin to org_admin_venue_save');
assert(/if \(pinFields\.lat\.value !== '' && pinFields\.lng\.value !== ''\) \{\s*body\.latitude/.test(page), 'the pin is sent whenever both coordinates were picked');
const mod = read('js/modules/venue-place-pick.js');
assert(/pickMode:\s*'value'/.test(mod) && !/upsert/.test(mod.replace(/\/\*[\s\S]*?\*\//g, '')), 'the picker uses value mode and never mentions upsert in code');

console.log(failures ? '\nFAILED: ' + failures : '\nAll checks passed.');
process.exit(failures ? 1 : 0);
