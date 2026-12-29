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
        if (mode === 'busy') return { ok: false, status: 429, json: async () => ({ error: 'running', reason: 'find_in_progress' }) };
        if (mode === 'err500') return { ok: false, status: 500, json: async () => ({ error: 'Internal error.' }) };
        if (mode === 'err403') return { ok: false, status: 403, json: async () => ({ error: 'Editor access required.' }) };
        if (mode === 'nodata') return { ok: true, status: 200, json: async () => ({ nothing: true }) };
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
    pkPanel.querySelector('[role="option"]').dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));   // click the old row (Enter no longer picks an old row after new typing)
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

    console.log('--- keyboard: the button never disables, moves focus to the box, and Tab does not commit a guess ---');
    mode = 'ok';
    const kb = window.document.createElement('input'); kb.id = 'kb'; kb.setAttribute('aria-label', 'Church address');
    window.document.body.appendChild(kb);
    const kbHidden = window.document.createElement('input'); kbHidden.type = 'hidden'; window.document.body.appendChild(kbHidden);
    window.iHymnsPlaceSearch.attach(kb, { minChars: 3, debounceMs: 0, hiddenIdInput: kbHidden });
    const kbLive = Array.from(window.document.querySelectorAll('[aria-live]')).pop();
    const kbBtn = kb.nextElementSibling.nextElementSibling;
    assert(kbBtn.tagName === 'BUTTON' && !kbBtn.disabled, 'with an empty box the button is still NOT disabled');
    kbBtn.focus();
    kbBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await flush();
    assert(/Type at least 3 characters/.test(kbLive.textContent), 'too little text is announced: ' + kbLive.textContent);
    assert(/^Search more thoroughly/.test(kbBtn.getAttribute('aria-label') || '') && /Church address/.test(kbBtn.getAttribute('aria-label') || ''), 'the button name starts with the visible words and includes the field label: ' + kbBtn.getAttribute('aria-label'));
    assert(kbBtn.style.minHeight === '24px' && kbBtn.style.minWidth === '24px', 'the button is at least 24 x 24 px (WCAG 2.5.8)');
    assert(kb.nextElementSibling.style.display === 'inline-block' && kbBtn.style.display === 'inline-flex', 'the button sits beside the credit line, not under it');
    kb.value = 'Belfast Hall';
    kbBtn.focus();
    assert(window.document.activeElement === kbBtn, 'focus starts on the button');
    kbBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    assert(window.document.activeElement === kb, 'clicking the button (as a keyboard does) moves focus into the box first');
    await flush();
    const kbPanel = window.document.getElementById(kb.getAttribute('aria-controls'));
    assert(kbPanel.style.display === 'block', 'the thorough results are showing');
    const kbUrls = urls.length;
    kb.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
    await flush();
    assert(kb.value === 'Belfast Hall' && kbHidden.value === '' && !urls.slice(kbUrls).some((u) => u.includes('action=upsert')), 'Tab with nobody having moved the highlight does NOT commit the first suggestion');
    kb.value = 'Belfast Hal'; kb.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    kb.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
    kb.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
    assert(kb.value === 'Belfast, UK', 'Tab after the person moved the highlight commits that suggestion (#1594 behaviour kept)');
    kb.value = 'Belfast Hal2'; kb.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    assert(kbPanel.style.display === 'block', 'the list is open again');
    const esc = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
    kb.dispatchEvent(esc); assert(kbPanel.style.display === 'none', 'Escape closes the list (focus is in the box, so it works)');
    kb.value = 'Belfast Hal3'; kb.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    kbBtn.focus();
    kbBtn.dispatchEvent(new window.FocusEvent('blur', { relatedTarget: null }));
    assert(kbPanel.style.display === 'none', 'leaving from the button to elsewhere closes the list at once');
    kb.value = 'Belfast Hal4'; kb.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
    kbBtn.dispatchEvent(new window.FocusEvent('blur', { relatedTarget: kb }));
    assert(kbPanel.style.display === 'block', 'moving from the button into the box keeps the list');

    console.log('--- typing search waiting is cancelled on blur; clearing the box cancels a running search ---');
    const db1 = window.document.createElement('input'); window.document.body.appendChild(db1);
    window.iHymnsPlaceSearch.attach(db1, { minChars: 1, debounceMs: 100 });
    mode = 'ok';
    const nb = urls.length;
    db1.value = 'Derry'; db1.dispatchEvent(new window.Event('input', { bubbles: true }));
    db1.dispatchEvent(new window.Event('blur'));
    await flush(250);
    assert(urls.length === nb, 'a typing search still waiting its turn is cancelled when focus leaves (nothing sent)');
    const pd = window.document.createElement('input'); window.document.body.appendChild(pd);
    window.iHymnsPlaceSearch.attach(pd, { minChars: 1, debounceMs: 100, pickMode: 'value' });
    const pdPanel = window.document.getElementById(pd.getAttribute('aria-controls'));
    pd.value = 'Newry'; pd.dispatchEvent(new window.Event('input', { bubbles: true })); await flush(180);
    pd.value = 'Newry2'; pd.dispatchEvent(new window.Event('input', { bubbles: true }));   // a search is now waiting its turn
    const npd = urls.length;
    pdPanel.querySelector('[role="option"]').dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));   // click the old result row
    await flush(250);
    assert(urls.length === npd && pdPanel.style.display === 'none', 'picking a result also cancels a typing search still waiting (nothing sent, list stays closed)');
    const cl = window.document.createElement('input'); window.document.body.appendChild(cl);
    window.iHymnsPlaceSearch.attach(cl, { minChars: 1, debounceMs: 0 });
    const clPanel = window.document.getElementById(cl.getAttribute('aria-controls'));
    mode = 'slow';
    cl.value = 'Down'; cl.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    cl.value = ''; cl.dispatchEvent(new window.Event('input', { bubbles: true }));
    if (release) release();
    await flush(50);
    assert(clPanel.style.display === 'none', 'clearing the box cancels the running search: its late answer does not open the list');
    mode = 'ok';
    cl.value = 'Down2'; cl.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
    await flush();
    assert(clPanel.style.display === 'block', 'and a new thorough search can start straight afterwards');

    console.log('--- a thorough answer drops an old arrow choice; too little text is shown and re-announced ---');
    mode = 'ok';
    {
        const e2 = window.document.createElement('input'); window.document.body.appendChild(e2);
        window.iHymnsPlaceSearch.attach(e2, { minChars: 3, debounceMs: 0 });
        const live2 = Array.from(window.document.querySelectorAll('[aria-live]')).pop();
        const pn2 = window.document.getElementById(e2.getAttribute('aria-controls'));
        const key2 = (k, extra) => e2.dispatchEvent(new window.KeyboardEvent('keydown', Object.assign({ key: k, bubbles: true, cancelable: true }, extra || {})));
        e2.value = 'Bel'; e2.dispatchEvent(new window.Event('input', { bubbles: true })); await flush();
        key2('ArrowDown');                                 // the person chose a row of the typing results
        key2('Enter', { shiftKey: true }); await flush();  // a thorough answer arrives with NO new typing
        key2('Tab');
        assert(e2.value === 'Bel', 'Tab after a thorough answer does not apply the earlier arrow choice (box stays: ' + e2.value + ')');
        e2.value = 'Be';
        key2('Enter', { shiftKey: true });
        assert(/at least 3 characters/i.test(pn2.textContent) && pn2.style.display === 'block', 'too little text: the message is SHOWN in the list, not only spoken');
        const first = live2.textContent;
        key2('Enter', { shiftKey: true });
        assert(/at least 3 characters/i.test(live2.textContent) && live2.textContent !== first, 'a repeat press changes the live-region text so it is spoken again');
    }

    console.log('--- plain messages: already running, 500, 403, no data (and the stale "Searching more thoroughly" is cleared) ---');
    for (const [m, want, label] of [['busy', /earlier thorough search is still finishing/i, 'already running'], ['err500', /unavailable/i, 'HTTP 500'], ['err403', /unavailable/i, 'HTTP 403'], ['nodata', /no data/i, 'no data']]) {
        const e1 = window.document.createElement('input'); window.document.body.appendChild(e1);
        window.iHymnsPlaceSearch.attach(e1, { minChars: 1, debounceMs: 0 });
        const live1 = Array.from(window.document.querySelectorAll('[aria-live]')).pop();
        const pn = window.document.getElementById(e1.getAttribute('aria-controls'));
        mode = m;
        e1.value = 'Msg ' + m; e1.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
        await flush();
        assert(want.test(live1.textContent) && !/Searching more thoroughly/.test(live1.textContent), label + ' is announced and the stale searching message is gone: ' + live1.textContent);
        assert(m !== 'busy' || (!/wait a minute/i.test(pn.textContent) && !/wait a minute/i.test(live1.textContent)), label + ': does not tell the person to wait a minute');
    }
    mode = 'ok';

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
