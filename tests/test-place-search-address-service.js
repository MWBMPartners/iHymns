/**
 * tests/test-place-search-address-service.js — #2434 step 1, the browser half
 *
 * ELI5: typing in an address box must never ask the slow, strict service (Nominatim). Only pressing
 * "Search more thoroughly" (or Shift+Enter) may. A failed search says "unavailable", not "no results".
 * The OpenStreetMap credit sits by the box on every page that uses the shared search.
 * Mutation-proven: see the commit message for exactly which breakages were tried and which turned this red.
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
    const dom = new JSDOM('<!doctype html><body><input id="a"><input id="b"><input id="t"><input id="p"></body>', { runScripts: 'dangerously', url: 'https://example.test/manage/venues.php' });
    const { window } = dom;
    const urls = [];
    let mode = 'ok';
    let release = null;   // 'slow' mode: the answer waits until the test calls release()
    window.fetch = async (url) => {
        urls.push(String(url));
        if (mode === 'down') return { ok: true, status: 200, json: async () => ({ results: [], unavailable: true }) };
        if (mode === 'empty') return { ok: true, status: 200, json: async () => ({ results: [] }) };
        if (mode === 'limited') return { ok: false, status: 429, json: async () => ({ error: 'rate' }) };
        if (mode === 'slow') await new Promise((r) => { release = r; });
        return { ok: true, status: 200, json: async () => ({ results: [{ display_name: 'Belfast, UK', type: 'city', address: { country: 'UK' } }] }) };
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
    const btn = credit.nextElementSibling;
    assert(!!btn && btn.tagName === 'BUTTON' && btn.classList.contains('ihymns-place-search-thorough'), 'a real "Search more thoroughly" button sits beside the credit line');
    assert(!panel.querySelector('.ihymns-place-search-thorough') && !btn.closest('[role="listbox"]') && !panel.contains(btn), 'the button is NOT inside the results list');
    assert(!btn.disabled && btn.tabIndex !== -1, 'the button can be reached with Tab once there is text to search for');
    assert(a.getAttribute('aria-keyshortcuts') === 'Shift+Enter' && btn.getAttribute('aria-keyshortcuts') === 'Shift+Enter', 'Shift+Enter is declared as the keyboard shortcut');
    const descId = (a.getAttribute('aria-describedby') || '').split(' ').pop();
    const desc = window.document.getElementById(descId);
    assert(!!desc && /Shift/.test(desc.textContent) && /Enter/.test(desc.textContent), 'the input is described by a line that explains Shift+Enter');
    a.value = 'Belf';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    assert(urls.every((u) => !u.includes('mode=find')), 'more typing still never sends mode=find');

    console.log('--- the button and Shift+Enter ask for the thorough search ---');
    let n0 = urls.length;
    const md = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
    btn.dispatchEvent(md);
    await flush();
    assert(urls.length === n0 && md.defaultPrevented, 'mousedown on the button only keeps focus in the box; it starts no search');
    btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await flush();
    assert(urls[urls.length - 1].includes('mode=find') && urls[urls.length - 1].includes('q=Belf'), 'a click (what a keyboard or screen reader sends) sends mode=find for the typed text');
    const before = urls.length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    assert(urls.length === before + 1 && urls[urls.length - 1].includes('mode=find'), 'Shift+Enter sends mode=find');
    a.value = 'Belfast';   // changed without waiting for the typing search
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    assert(urls[urls.length - 1].includes('mode=find') && urls[urls.length - 1].includes('q=Belfast'), 'Shift+Enter searches the text in the box right now');
    const nr = urls.length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, repeat: true, bubbles: true, cancelable: true }));
    await flush();
    assert(urls.length === nr, 'a held-down Shift+Enter (key repeat) starts nothing');
    const plainEnter = urls.filter((u) => u.includes('action=search')).length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    await flush();
    assert(urls.filter((u) => u.includes('action=search')).length === plainEnter, 'plain Enter never starts another search (it only picks the highlighted result)');

    console.log('--- a thorough search already running is not started twice; a late typing search cannot replace it ---');
    mode = 'slow';
    const ns = urls.length;
    a.value = 'Belfast Hall';
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await flush();
    assert(urls.length === ns + 1, 'while one thorough search is in flight another is ignored (' + (urls.length - ns) + ' sent)');
    if (release) release();
    await flush();
    mode = 'ok';
    // typing then pressing find straight away: the pending typing search must not be sent later
    a.value = 'Londonderry';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    const nt = urls.length;
    a.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush(80);
    const fresh = urls.slice(nt);
    assert(fresh.length === 1 && fresh[0].includes('mode=find'), 'the debounced typing search is cancelled when a thorough search starts: ' + JSON.stringify(fresh));

    console.log('--- leaving the box cancels a search in flight (it must not reopen the panel) ---');
    mode = 'slow';
    a.value = 'Armagh';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    a.dispatchEvent(new window.Event('blur'));
    await flush(250);   // the panel's own delayed close has run; now the late answer arrives
    if (release) release();
    await flush(50);
    assert(panel.style.display === 'none', 'a late answer after leaving the box does not reopen the panel');
    mode = 'ok';

    console.log('--- picking a result cancels a search still in flight ---');
    const pk = window.document.getElementById('p');
    window.iHymnsPlaceSearch.attach(pk, { minChars: 1, debounceMs: 0, pickMode: 'value' });
    const pkPanel = window.document.getElementById(pk.getAttribute('aria-controls'));
    mode = 'ok';
    pk.value = 'Bel'; pk.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    mode = 'slow';
    pk.value = 'Belf'; pk.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    pk.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    if (release) release();
    await flush(50);
    assert(pkPanel.style.display === 'none', 'a late answer after picking does not reopen the panel');
    mode = 'ok';

    console.log('--- typing never auto-runs the thorough search, even when nothing is found or the service is down ---');
    for (const m of ['empty', 'down']) {
        mode = m;
        const nm = urls.length;
        a.value = 'Zzqxj' + m;
        a.dispatchEvent(new window.Event('input', { bubbles: true }));
        await flush(80);
        assert(urls.length === nm + 1 && !urls.slice(nm).some((u) => u.includes('mode=find')), 'typing with an "' + m + '" answer sends no mode=find follow-up: ' + JSON.stringify(urls.slice(nm)));
    }

    console.log('--- too many searches is said plainly and announced ---');
    mode = 'limited';
    a.value = 'Dublin';
    a.dispatchEvent(new window.Event('input', { bubbles: true }));
    await flush();
    assert(/Too many searches/.test(panel.textContent) && /wait a minute/i.test(panel.textContent), 'a 429 says "Too many searches — wait a minute"');
    const live = Array.from(window.document.querySelectorAll('[aria-live]')).map((e) => e.textContent).join('|');
    assert(/Too many searches/.test(live), 'the 429 is announced in the live region: ' + live);
    mode = 'ok';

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
