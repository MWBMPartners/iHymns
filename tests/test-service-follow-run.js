/**
 * iHymns — What a person following a service sees (#2305, D-037, D-038, plan phase W6)
 *
 * ELI5: followers see "Song 3 of 7 · Next: …", or "Next: song 4 of 7" when they
 * may not be told the next title; a step that is not a song is a big card; an
 * Order button appears only if the leader left "Show the order" on. This test
 * runs the REAL pure rules and the REAL page pieces on a pretend page, then
 * reads the tree (never a typed list) for the wiring that has to stay.
 *
 * MUTATION PROOFS (break, see red, restore) are listed in the commit message.
 *
 *   node tests/test-service-follow-run.js
 */
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const ROOT = join(process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js'));
const MODULES = join(ROOT, 'modules');
const read = (n) => readFileSync(join(MODULES, n), 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

console.log('1 — the pure rules (real service-run.js)');
const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);
const order = run.buildRunningOrder(['A-1', 'cue:p', 'B-2', 'C-3'], { 'A-1': 'Alpha', 'cue:p': 'Prayer', 'B-2': 'Bravo', 'C-3': 'Charlie' });
const b0 = run.buildRunBlock(order, 0, true);
check('the leader block says position, total, switch, and what is next', b0.position === 1 && b0.total === 4 && b0.showOrder === true && b0.current.kind === 'song' && b0.next.kind === 'cue' && b0.next.label === 'Prayer');
check('a next song carries its id (the server reads it, then removes it — D-038)', run.buildRunBlock(order, 1, true).next.songId === 'B-2');
check('a step is current by its name', run.buildRunBlock(order, 1, true).current.label === 'Prayer');
check('the last slot has no next', run.buildRunBlock(order, 3, true).next === undefined);
check('"Show the order" off is carried', run.buildRunBlock(order, 0, false).showOrder === false);
check('a place not in the order gives no block', run.buildRunBlock(order, 9, true) === null);
const st = run.serviceStart('L1', 'Sunday', 0, new Date());
check('a new service shows the order by default', st.showOrder === true && run.serviceParse(JSON.stringify(st)).showOrder === true);
check('the switch survives saving and reading back', run.serviceParse(JSON.stringify(run.serviceSetShowOrder(st, false))).showOrder === false);
check('an old record with no switch reads as on', run.serviceParse(JSON.stringify({ ...st, showOrder: undefined })).showOrder === true);

const song = { position: 3, total: 7, showOrder: true, current: { kind: 'song' }, next: { kind: 'song', available: true, title: 'Amazing Grace' } };
let v = run.followerRunView(song);
check('a follower reads "Song 3 of 7 · Next: Amazing Grace"', v.countText === 'Song 3 of 7' && v.nextText === 'Next: Amazing Grace' && v.isCue === false);
v = run.followerRunView({ ...song, next: { kind: 'song', available: false } });
check('a follower who may not see the title reads "Next: song 4 of 7" (D-038)', v.nextText === 'Next: song 4 of 7');
check('and no title is ever invented', !/Amazing/.test(JSON.stringify(v)));
v = run.followerRunView({ position: 4, total: 7, showOrder: true, current: { kind: 'cue', label: 'Prayer' }, next: { kind: 'song', available: false } });
check('a step shows its name large and "Step 4 of 7"', v.isCue && v.title === 'Prayer' && v.countText === 'Step 4 of 7' && v.nextText === 'Next: step 5 of 7');
check('a next step is named', run.followerRunView({ position: 1, total: 3, current: { kind: 'song' }, next: { kind: 'cue', label: 'Sermon' } }).nextText === 'Next: Sermon');
check('the last place says so', run.followerRunView({ position: 7, total: 7, current: { kind: 'song' } }).nextText === 'Last song');
check('once a step has been seen the word stays "Step"', run.followerRunView(song, true).countText === 'Step 3 of 7');
check('the switch off hides the order button flag', run.followerRunView({ ...song, showOrder: false }).showOrder === false);
check('a bad block gives nothing', run.followerRunView(null) === null && run.followerRunView({ position: 0, total: 3 }) === null && run.followerRunView({ position: 5, total: 3 }) === null);
const rows = run.followerOrderRows(run.followerRunView(song));
check('the order sheet has one row per step with done / now / next / later', rows.length === 7 && rows.map((r) => r.state).join() === 'done,done,now,next,later,later,later');
check('only the next row carries the (allowed) title; others are only numbered', rows[3].text === 'Amazing Grace' && rows[4].text === 'Song 5' && rows[0].text === 'Song 1');
check('the sheet is capped', run.followerOrderRows(run.followerRunView({ position: 1, total: 9999, current: { kind: 'song' } })).length === 200);

console.log('\n2 — the real page pieces on a pretend page');
const dom = new JSDOM('<!doctype html><body><main class="main-content"></main></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}
for (const k of ['requestAnimationFrame', 'cancelAnimationFrame']) Object.defineProperty(globalThis, k, { value: dom.window[k].bind(dom.window), configurable: true, writable: true });
const ui = await import(pathToFileURL(join(MODULES, 'service-follow-run.js')).href);
check('nothing is drawn without a block', ui.showFollowerRun(undefined) === false && !document.getElementById('service-follow-run'));
check('a song place draws the strip', ui.showFollowerRun(song) === true && /Song 3 of 7/.test(document.getElementById('service-follow-run').textContent) && /Next: Amazing Grace/.test(document.getElementById('service-follow-run').textContent));
check('no step card on a song', !document.getElementById('service-follow-cue'));
check('the strip makes room, like the leader\'s', document.body.classList.contains('has-service-strip'));
const frame = () => new Promise((r) => dom.window.requestAnimationFrame(() => r()));
await frame();
const region = () => document.getElementById('ihymns-live-region');
check('a new place is announced once through the shared announcer', /Song 3 of 7\. Next: Amazing Grace/.test(region()?.textContent || ''));
region().textContent = '';
ui.showFollowerRun(song);
await frame();
check('the same place again is NOT announced a second time', (region()?.textContent || '') === '');
check('drawing the same place again leaves ONE strip', document.querySelectorAll('#service-follow-run').length === 1);
const orderBtn = document.querySelector('[data-follow-order]');
orderBtn.click();
const sheet = document.getElementById('service-follow-order');
check('Order opens a labelled dialog with focus inside and the current row marked', !!sheet && sheet.getAttribute('role') === 'dialog' && sheet.getAttribute('aria-labelledby') === 'service-follow-order-title' && sheet.contains(document.activeElement) && sheet.querySelectorAll('[aria-current="true"]').length === 1);
sheet.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape closes it and focus returns to the Order button', !document.getElementById('service-follow-order') && document.activeElement === orderBtn);
ui.showFollowerRun({ ...song, showOrder: false });
check('with "Show the order" off there is no Order button — but the place and next still show', !document.querySelector('[data-follow-order]') && /Song 3 of 7/.test(document.getElementById('service-follow-run').textContent) && /Next:/.test(document.getElementById('service-follow-run').textContent));
ui.showFollowerRun({ position: 4, total: 7, showOrder: true, current: { kind: 'cue', label: 'Prayer <b>' }, next: { kind: 'song', available: false } });
const cue = document.getElementById('service-follow-cue');
check('a step shows its name large, as text, with "Step 4 of 7"', cue.querySelector('.service-cue-title').textContent === 'Prayer <b>' && !cue.querySelector('b') && /Step 4 of 7/.test(cue.textContent));
check('the step card says what is next', /Next: step 5 of 7/.test(cue.textContent));
check('the step card has an Order button when allowed', !!cue.querySelector('[data-follow-order-cue]'));
ui.showFollowerRun(song);
check('going back to a song removes the step card', !document.getElementById('service-follow-cue'));
ui.showFollowerRun({ position: 2, total: 2, current: { kind: 'song' } });
ui.removeFollowerRun();
check('removing takes every piece away and gives the room back (rule #32)', !document.getElementById('service-follow-run') && !document.getElementById('service-follow-cue') && !document.getElementById('service-follow-order') && !document.body.classList.contains('has-service-strip'));

console.log('\n3 — the tree');
const fr = read('service-follow-run.js');
const frc = strip(fr);
const ids = [...frc.matchAll(/\.id\s*=\s*'([a-z-]+)'/g)].map((m) => m[1]);
const declared = [...(/FOLLOWER_RUN_IDS\s*=\s*\[([^\]]*)\]/.exec(frc)?.[1] || '').matchAll(/'([a-z-]+)'/g)].map((m) => m[1]);
check('every id the file puts on <body> is in its own removal list (derived from the file)', ids.length >= 3 && ids.every((i) => declared.includes(i)), ids.join());
const body = frc.slice(frc.indexOf('export function showFollowerRun'));
check('showFollowerRun tears down BEFORE its first early return (rule #32)', body.indexOf('.remove()') > -1 && body.indexOf('.remove()') < body.indexOf('return false'));
check('nothing here reads a next song id (D-038)', !/\.songId\b|songId/.test(frc) && !/songId/.test(strip(run.followerRunView.toString() + run.followerOrderRows.toString())));
check('no script element, no network call, no inline handler (rules #30, #31)', !/createElement\(\s*['"]script['"]|\bfetch\(|apiFetch|\bon[a-z]+="/.test(frc));
check('text reaches the screen escaped', /escapeHtml\(view\.title\)/.test(frc) && /escapeHtml\(r\.text\)/.test(frc));

const clients = readdirSync(MODULES).filter((n) => n.endsWith('.js')).filter((n) => /showFollowerRun/.test(strip(read(n))) && n !== 'service-follow-run.js');
check('both follower clients use the one module (found from the tree)', clients.includes('service-follow.js') && clients.includes('live-follow.js'), clients.join());
for (const n of clients) {
    const s = strip(read(n));
    check(`${n}: shows the place on join and on every change, and removes it when following stops`, (s.match(/showFollowerRun\(/g) || []).length >= 2 && /removeFollowerRun\(\)/.test(s));
}
const sf = strip(read('service-follow.js'));
check('service-follow.js asks again after a reload (rev 0), so the strip comes back', /this\.rev = 0;/.test(sf) && !/this\.rev = \(typeof saved\.rev/.test(sf));
const lf = strip(read('live-follow.js'));
check('the live host sends the run block inside state, and de-dupes on it', /body\.state = \{ run \}/.test(lf) && /JSON\.stringify\(run\)/.test(lf));
const sl = strip(read('setlist.js'));
check('the set list pushes the place when a step card is drawn, on each song render, and when the service ends', (sl.match(/this\._pushRun\(\)/g) || []).length >= 4);
check('the "Show the order" switch is offered only while hosting', /followers: this\.app\.liveFollow\?\.hostCode/.test(sl));
const sm = strip(read('service-mode.js'));
check('the switch is a labelled switch control', /role="switch" id="service-show-order"/.test(sm) && /for="service-show-order"/.test(sm));

const css = readFileSync(join(here, '..', 'appWeb', 'public_html', 'css', 'app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const minH = (cls) => { const m = new RegExp('\\.' + cls + '\\s*\\{([^}]*)\\}').exec(css); const h = m && /min-height:\s*(\d+)px/.exec(m[1]); return h ? +h[1] : 0; };
check('the Order button, the order rows and the switch are at least 44px tall (read from app.css)', ['service-strip-btn', 'service-follow-order-row', 'service-follow-switch'].every((c) => minH(c) >= 44), ['service-strip-btn', 'service-follow-order-row', 'service-follow-switch'].map(minH).join());
check('the step card sits under the follow banner so Leave stays reachable', (() => { const z = /\.service-cue\s*\{[^}]*z-index:\s*(\d+)/.exec(css); return z && +z[1] < 1080; })());

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
console.log('All follower screen assertions passed.');
process.exit(0);
