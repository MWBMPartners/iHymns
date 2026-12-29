/**
 * tests/test-place-search-address-service.js — #2434 step 1, the browser half
 *
 * ELI5: typing in an address box must never ask the slow, strict service (Nominatim). Only pressing
 * "Search more thoroughly" (or Shift+Enter) may. A failed search says "unavailable", not "no results".
 * The OpenStreetMap credit sits by the box on every page that uses the shared search.
 * Mutation-proven (see the commit message): drop `&mode=find` gating, the credit, or the unavailable branch -> red.
 *
 * The page check is derived from the tree: every PHP file under appWeb that loads place-search.js (or whose
 * shared head does) must not carry its OWN credit copy, and place-search.js must be the single owner of the text.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.join(__dirname, '..', 'appWeb', 'public_html');
const MODULE_PATH = path.join(ROOT, 'js', 'modules', 'place-search.js');
const CREDIT = 'Address search by OpenStreetMap contributors';

let failures = 0;
function assert(cond, label) { if (cond) { console.log('  PASS  ' + label); } else { failures++; console.log('  FAIL  ' + label); } }
const flush = (ms) => new Promise((r) => setTimeout(r, ms == null ? 20 : ms));

function walk(dir, out = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        if (e.name === 'vendor' || e.name === 'node_modules') continue;
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p, out); else out.push(p);
    }
    return out;
}

async function main() {
    const src = fs.readFileSync(MODULE_PATH, 'utf8');
    const dom = new JSDOM('<!doctype html><body><input id="a"><input id="b"><input id="t"></body>', { runScripts: 'dangerously', url: 'https://example.test/manage/venues.php' });
    const { window } = dom;
    const urls = [];
    let mode = 'ok';
    window.fetch = async (url) => {
        urls.push(String(url));
        if (mode === 'down') return { ok: true, json: async () => ({ results: [], unavailable: true }) };
        return { ok: true, json: async () => ({ results: [{ display_name: 'Belfast, UK', type: 'city', address: { country: 'UK' } }] }) };
    };
    const s = window.document.createElement('script'); s.textContent = src; window.document.head.appendChild(s);

    console.log('--- credit ---');
    const a = window.document.getElementById('a');
    window.iHymnsPlaceSearch.attach(a, { minChars: 1, debounceMs: 0 });
    const credit = a.nextElementSibling;
    assert(!!credit && credit.textContent === CREDIT, 'the OpenStreetMap credit sits right after the address box');
    assert(credit.querySelector('a') && credit.querySelector('a').href === 'https://www.openstreetmap.org/copyright', 'the credit links to the OpenStreetMap copyright page');

    console.log('--- typing never asks the thorough service ---');
    a.value = 'Bel';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    assert(urls.length === 1 && !urls[0].includes('mode=find'), 'typing sends a plain search (no mode=find): ' + urls[0]);
    const panel = window.document.getElementById(a.getAttribute('aria-controls'));
    const btn = panel.querySelector('.ihymns-place-search-thorough');
    assert(!!btn, 'a "Search more thoroughly" button is offered under the results');
    a.value = 'Belf';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    assert(urls.every((u) => !u.includes('mode=find')), 'more typing still never sends mode=find');

    console.log('--- the button and Shift+Enter ask for the thorough search ---');
    panel.querySelector('.ihymns-place-search-thorough').dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));
    await flush();
    assert(urls[urls.length - 1].includes('mode=find') && urls[urls.length - 1].includes('q=Belf'), 'pressing the button sends mode=find for the typed text');
    const before = urls.length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    assert(urls.length === before + 1 && urls[urls.length - 1].includes('mode=find'), 'Shift+Enter sends mode=find');
    const plainEnter = urls.filter((u) => u.includes('action=search')).length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    await flush();
    assert(urls.filter((u) => u.includes('action=search')).length === plainEnter, 'plain Enter never starts another search (it only picks the highlighted result)');

    console.log('--- a failed search says so, it is not "no results" ---');
    mode = 'down';
    a.value = 'Belfas';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    assert(/unavailable/i.test(panel.textContent) && !/No matching/i.test(panel.textContent), 'unavailable answer shows "unavailable", not "No matching places"');

    console.log('--- other consumers (own searchUrl) get no credit or button ---');
    mode = 'ok';
    const t = window.document.getElementById('t');
    window.iHymnsPlaceSearch.attach(t, { minChars: 1, debounceMs: 0, searchUrl: (q) => '/tune?q=' + q, parseResults: (d) => d.results });
    assert(!(t.nextElementSibling && t.nextElementSibling.getAttribute('data-osm-credit')), 'a non-address consumer is not given the OpenStreetMap credit');

    console.log('--- tree-derived: the credit has ONE owner and every place-search page gets it ---');
    const files = walk(ROOT).filter((f) => f.endsWith('.php') || f.endsWith('.js'));
    const owners = files.filter((f) => fs.readFileSync(f, 'utf8').includes(CREDIT));
    assert(owners.length === 1 && owners[0] === MODULE_PATH, 'only place-search.js contains the credit text (found: ' + owners.map((f) => path.relative(ROOT, f)).join(', ') + ')');
    const pages = files.filter((f) => f.endsWith('.php')).filter((f) => /place-search\.js|iHymnsPlaceSearch/.test(fs.readFileSync(f, 'utf8')));
    const headLibs = fs.readFileSync(path.join(ROOT, 'manage', 'includes', 'head-libs.php'), 'utf8');
    const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"])\/\/[^\n]*/g, '$1');
    const bad = pages.filter((f) => {
        const t2 = fs.readFileSync(f, 'utf8');
        const code = strip(t2);
        if (!/iHymnsPlaceSearch\.attach\(/.test(code)) { return false; }
        return !(/place-search\.js/.test(code) || (/head-libs\.php/.test(code) && /place-search\.js/.test(headLibs)));
    });
    assert(pages.length >= 5, 'found the place-search pages from the tree (' + pages.length + ')');
    assert(bad.length === 0, 'every page that attaches the search also loads the shared module: ' + bad.map((f) => path.relative(ROOT, f)).join(', '));

    console.log(failures === 0 ? '\nOK' : '\n' + failures + ' FAILED');
    process.exit(failures === 0 ? 0 : 1);
}
main();
