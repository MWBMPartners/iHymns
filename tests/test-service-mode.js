/**
 * iHymns — Service mode screen (#2305, D-037/D-038, plan phase W2a)
 *
 * ELI5: running a set list as a service needs a top strip, big Previous/Next,
 * a List button, an "End service?" question, a "Back to service" strip and
 * "Resume until midnight". This test runs the REAL modules (the pure record
 * logic, and the screen pieces in a pretend browser) and reads the real source
 * to check the things a person cannot see go wrong: every piece is torn down
 * first on every navigation (rule #32), every tap target is 44px or more, the
 * saved record is cleared at sign-out (rule #54), and nothing is injected as an
 * inline script or fetched over the network from the screen code (rules #30, #31).
 *
 * MUTATION PROOFS (break, see red, restore) are recorded in the commit message.
 *
 *   node tests/test-service-mode.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = join(here, '..', 'appWeb', 'public_html');
const MODULES = join(PUB, 'js', 'modules');
const read = (p) => readFileSync(p, 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);
const modSrc = read(join(MODULES, 'service-mode.js'));
const setlistSrc = read(join(MODULES, 'setlist.js'));
const cssSrc = strip(read(join(PUB, 'css', 'app.css')));

console.log('1 — the service record (real service-run.js)');
const noon = new Date(2026, 11, 20, 12, 0, 0);
const s0 = run.serviceStart('sl-1', 'Sunday', 2, noon);
check('starts active at the given slot', s0.active === true && s0.place === 2 && s0.listId === 'sl-1');
check('it holds no song ids or titles (the order is re-read live)', !('songIds' in s0) && !('titles' in s0));
check('expires at the end of the local day', s0.expiresAt === new Date(2026, 11, 21, 0, 0, 0).getTime());
check('survives a save and read back', JSON.stringify(run.serviceParse(JSON.stringify(s0))) === JSON.stringify(s0));
check('rubbish is null', run.serviceParse('x') === null && run.serviceParse('{"v":2}') === null && run.serviceParse(null) === null
    && run.serviceParse(JSON.stringify({ ...s0, place: -1 })) === null && run.serviceParse(JSON.stringify({ ...s0, listId: '' })) === null);
check('running needs active + armed + same day', run.serviceIsRunning(s0, true, noon) === true
    && run.serviceIsRunning(s0, false, noon) === false
    && run.serviceIsRunning(s0, true, new Date(2026, 11, 21, 0, 0, 1)) === false);
const ended = run.serviceEnd(s0);
check('ending keeps the place but is not running', ended.active === false && ended.place === 2 && run.serviceIsRunning(ended, true, noon) === false);
check('an ended service can be resumed until midnight, not after',
    run.serviceCanResume(ended, true, noon) === true && run.serviceCanResume(ended, true, new Date(2026, 11, 21, 0, 0, 1)) === false);
check('a service whose tab was closed (not armed) can be resumed', run.serviceCanResume(s0, false, noon) === true);
check('a running service is not offered Resume', run.serviceCanResume(s0, true, noon) === false);
check('moving the place does not change the original', run.serviceAtPlace(s0, 4).place === 4 && s0.place === 2);
check('top strip text', run.serviceStripText({ name: 'Sunday', position: 3, total: 7, nextTitle: 'Amazing Grace' }) === 'Sunday \u00b7 Song 3 of 7 \u00b7 Next: Amazing Grace');
check('top strip says Last song at the end', run.serviceStripText({ name: 'S', position: 7, total: 7, nextTitle: null }).endsWith('Last song'));
check('top strip without a next title says Next song', run.serviceStripText({ name: '', position: 1, total: 3, nextTitle: null }) === 'Song 1 of 3 \u00b7 Next song');

console.log('\n2 — the pieces, in a pretend browser (real service-mode.js)');
const dom = new JSDOM('<!doctype html><body><main class="main-content"><button id="opener">x</button></main></body>');
globalThis.window = dom.window; globalThis.document = dom.window.document;
const ui = await import(pathToFileURL(join(MODULES, 'service-mode.js')).href);
const order = [{ id: 'A-1', title: 'Amazing Grace', index: 0 }, { id: 'B-2', title: 'How Great', index: 1 }, { id: 'A-1', title: 'Amazing Grace', index: 2 }];
let ended1 = 0, picked = null, confirmed = 0;
ui.renderTopStrip({ text: 'Sunday · Song 2 of 3 · Next: Amazing Grace', onEnd: () => { ended1++; } });
check('top strip shown with the words', document.getElementById('service-top-strip')?.textContent.includes('Song 2 of 3'));
check('body makes room for it', document.body.classList.contains('has-service-strip'));
document.querySelector('[data-service-end]').click();
check('End service on the strip fires its handler (the question is asked by the caller)', ended1 === 1);
ui.renderBackStrip({ href: '/song/B-2', text: 'Song 2 of 3' });
const back = document.querySelector('#service-back-strip a');
check('back strip is a real link to the current song through the router', back?.getAttribute('href') === '/song/B-2' && back.dataset.navigate === 'song' && /Back to service/.test(back.textContent));
ui.openListSheet({ order, place: 2, name: 'Sunday', onPick: (s) => { picked = s; } });
const sheet = document.getElementById('service-list-sheet');
check('list sheet is a labelled modal dialog', sheet.getAttribute('role') === 'dialog' && sheet.getAttribute('aria-modal') === 'true' && !!document.getElementById(sheet.getAttribute('aria-labelledby')));
check('every slot is a row, a repeated song appears twice', sheet.querySelectorAll('[data-service-slot]').length === 3);
check('only the current slot is marked (by position, not song id)', sheet.querySelectorAll('[aria-current="true"]').length === 1 && sheet.querySelector('[aria-current="true"]').dataset.serviceSlot === '2');
check('focus starts on the current row', document.activeElement === sheet.querySelector('[aria-current="true"]'));
sheet.querySelector('[data-service-slot="1"]').click();
check('picking a row hands back that slot and closes the sheet', picked?.index === 1 && !document.getElementById('service-list-sheet'));
ui.openListSheet({ order, place: 0, name: 'Sunday', onPick: () => {} });
document.getElementById('service-list-sheet').dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape closes the sheet', !document.getElementById('service-list-sheet'));
document.getElementById('opener').focus();
ui.openEndConfirm({ onConfirm: () => { confirmed++; } });
const conf = document.getElementById('service-end-confirm');
check('End service question is an alert dialog', conf.getAttribute('role') === 'alertdialog' && /End service\?/.test(conf.textContent));
check('the safe answer has focus first', document.activeElement === conf.querySelector('[data-service-cancel]'));
conf.querySelector('[data-service-cancel]').click();
check('Keep going closes without ending, and focus returns', confirmed === 0 && !document.getElementById('service-end-confirm') && document.activeElement === document.getElementById('opener'));
ui.openEndConfirm({ onConfirm: () => { confirmed++; } });
document.querySelector('[data-service-confirm]').click();
check('End service confirms', confirmed === 1 && !document.getElementById('service-end-confirm'));
ui.openEndConfirm({ onConfirm: () => {} });
ui.openListSheet({ order, place: 0, name: 'S', onPick: () => {} });
ui.teardownServiceUi();
check('teardown removes every piece and the body class', ui.SERVICE_OVERLAY_IDS.every((id) => !document.getElementById(id)) && !document.body.classList.contains('has-service-strip'));

console.log('\n3 — read from the real source (nothing typed by hand)');
const mod = strip(modSrc);
const idsInFile = [...new Set([...mod.matchAll(/(?:openDialog\(|el\.id\s*=\s*)\s*'(service-[a-z-]+)'/g)].map((m) => m[1]))];
check('the file creates at least four overlay ids', idsInFile.length >= 4, idsInFile.join());
check('SERVICE_OVERLAY_IDS lists every id the file creates', idsInFile.every((id) => ui.SERVICE_OVERLAY_IDS.includes(id)) && ui.SERVICE_OVERLAY_IDS.every((id) => idsInFile.includes(id)), idsInFile.join());
const m = /^    renderSongNavigation\(\) \{/m.exec(setlistSrc);
const body = m ? strip(setlistSrc.slice(m.index)) : '';
const firstReturn = body.search(/\breturn\b/);
const teardownAt = body.indexOf('teardownServiceUi()');
check('renderSongNavigation tears the service pieces down BEFORE its first return (rule #32)', teardownAt > 0 && firstReturn > teardownAt, `teardown@${teardownAt} return@${firstReturn}`);
const cm = /^    clearPlaylistContext\(\) \{/m.exec(setlistSrc);
check('leaving the set tears them down too', cm && strip(setlistSrc.slice(cm.index, cm.index + 2500)).includes('teardownServiceUi()'));
check('leaving a running set marks the service ended (resumable)', cm && /serviceEnd\(svc\)/.test(strip(setlistSrc.slice(cm.index, cm.index + 2500))));
check('the router calls renderSongNavigation on every navigation, before the song-page branch', /this\.app\.setList\?\.renderSongNavigation\(\)/.test(strip(read(join(MODULES, 'router.js')))));
check('no inline script and no network call in the screen code (rules #30, #31)', !/<script/i.test(mod) && !/\bfetch\(|XMLHttpRequest|apiFetch/.test(mod));
check('no new endpoint: setlist.js adds no service action to /api', !/action=service_run|service_run_/.test(strip(setlistSrc)));

console.log('\n4 — 44px touch targets (read from app.css)');
const px = (v) => { const r = /^(-?\d*\.?\d+)(px|rem)$/.exec(String(v).trim()); return r ? (r[2] === 'px' ? +r[1] : +r[1] * 16) : null; };
function minHeight(sel) {
    let best = null;
    for (const r of cssSrc.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
        if (!r[1].split(',').map((x) => x.trim()).includes(sel)) continue;
        const d = /(?:^|;|\s)min-height\s*:\s*([^;]+)/.exec(r[2]);
        if (d) best = px(d[1]);
    }
    return best;
}
const emitted = new Set();
for (const mm of mod.matchAll(/class(?:Name)?=?\s*["'`]([^"'`]*)["'`]/g)) for (const c of mm[1].replace(/\$\{/g, ' ${').split(/\s+/)) if (/^service-(strip-btn|strip-link|list-row)$|^setlist-end-btn$/.test(c)) emitted.add(c);
check('the tappable classes are found in the source', emitted.size >= 4, [...emitted].join());
for (const c of emitted) check(`.${c} is at least 44px tall`, (minHeight(`.${c}`) ?? 0) >= 44, String(minHeight(`.${c}`)));
const setSrc = strip(setlistSrc);
check('the List button is a playlist-bar-btn (44px) and the bar is bigger in a service', /playlist-bar-btn playlist-bar-list/.test(setSrc) && (minHeight('.playlist-bar--service .playlist-bar-btn') ?? 0) >= 64);

console.log('\n5 — start, resume, tap-a-row, sign-out');
check('a Start service button is on the set list page', /id="setlist-service-start-btn"/.test(setSrc) && /Start service/.test(setSrc));
check('Resume service is offered only when the record says so', /_canResumeService\(list\)\s*\?/.test(setSrc) && /id="setlist-service-resume-btn"/.test(setSrc));
check('tapping a song row starts the service at THAT row (position, rule #51)', /closest\('\.setlist-song-item'\)/.test(setSrc) && /_beginService\(list, Number\.isInteger\(slot\)/.test(setSrc));
check('the in-service bar has no small exit cross, ending asks first', /const exitBtn = service \? ''/.test(setSrc) && /openEndConfirm\(\{ onConfirm: \(\) => this\.endService\(\)/.test(setSrc));
const consts = await import(pathToFileURL(join(PUB, 'js', 'constants.js')).href);
const owner = await import(pathToFileURL(join(MODULES, 'account-data-owner.js')).href);
check('the record key is a constant, set aside and cleared at sign-out (rule #54)', typeof consts.STORAGE_SERVICE_MODE === 'string' && owner.PERSONAL_DATA_KEYS.includes(consts.STORAGE_SERVICE_MODE));
check('no raw copy of the key outside constants.js', !new RegExp(consts.STORAGE_SERVICE_MODE).test(setSrc) && !new RegExp(consts.STORAGE_SERVICE_MODE).test(mod));
check('the end of the day is the one the pure module computes', /msUntilLocalMidnight/.test(read(join(MODULES, 'service-run.js'))) && /expiresAt/.test(read(join(MODULES, 'service-run.js'))));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
