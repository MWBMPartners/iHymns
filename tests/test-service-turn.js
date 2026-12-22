/**
 * iHymns — two-level controls in a service (#2305, D-037, D-038 item 4, plan phase W2b)
 *
 * ELI5: in a running service a pedal, a clicker, Page Down, Space and the arrow
 * keys scroll a screenful; when there is nothing more to scroll, the FIRST press
 * says "End of song. Next: … press again" and only the SECOND press changes
 * song. The on-screen buttons and swipe are unchanged (they go straight away).
 * Settings can switch back to verse-by-verse jumping (#1267).
 *
 * This test runs the REAL pure functions, the REAL "press again" note, and the
 * REAL SetList.serviceTurn() against a pretend page, then reads the source tree
 * to check that every door a pedal can come through goes to that one method
 * first and that the setting, its page control and its default agree.
 *
 * MUTATION PROOFS (break, see red, restore) are recorded in the commit message.
 *
 *   node tests/test-service-turn.js
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join, relative } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = join(here, '..', 'appWeb', 'public_html');
const JS = process.env.JS_ROOT || join(PUB, 'js');
const MODULES = join(JS, 'modules');
const read = (p) => readFileSync(p, 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);

console.log('1 — which keys turn the service (real service-run.js)');
const K = (key, extra = {}) => run.serviceKeyDirection({ key, ...extra });
check('Page Down, Right arrow and Space go forward', K('PageDown') === 'next' && K('ArrowRight') === 'next' && K(' ') === 'next');
check('Page Up, Left arrow and Shift+Space go back', K('PageUp') === 'prev' && K('ArrowLeft') === 'prev' && K(' ', { shiftKey: true }) === 'prev');
check('other keys are not ours', K('a') === null && K('Enter') === null && K('ArrowDown') === null && K('Tab') === null);
check('a modifier makes it someone else\'s shortcut', K('ArrowRight', { ctrlKey: true }) === null && K('PageDown', { metaKey: true }) === null && K(' ', { altKey: true }) === null);

console.log('\n2 — one screenful (real maths)');
const base = { scrollTop: 0, viewport: 800, scrollHeight: 3000, covered: 200 };
const s1 = run.screenfulTarget(base, 'next');
check('a screenful is the visible height less a two-line overlap', s1.top === 800 - 200 - run.SCREENFUL_OVERLAP_PX && !s1.atEdge, JSON.stringify(s1));
check('previous never goes above the top', run.screenfulTarget({ ...base, scrollTop: 100 }, 'prev').top === 0);
check('next never goes past the bottom', run.screenfulTarget({ ...base, scrollTop: 2100 }, 'next').top === 2200);
check('at the bottom (within 2px) next is "at the edge"', run.screenfulTarget({ ...base, scrollTop: 2199 }, 'next').atEdge === true);
check('at the top prev is "at the edge", not at the top it is not', run.screenfulTarget(base, 'prev').atEdge === true && run.screenfulTarget({ ...base, scrollTop: 50 }, 'prev').atEdge === false);
check('a song that fits on one screen is at the edge at once', run.screenfulTarget({ scrollTop: 0, viewport: 800, scrollHeight: 700, covered: 200 }, 'next').atEdge === true);
check('a tiny window still moves by at least 40px', run.screenfulTarget({ scrollTop: 0, viewport: 100, scrollHeight: 3000, covered: 90 }, 'next').top === 40);

console.log('\n3 — scroll, ask, then move (real decision)');
const D = (o) => run.turnDecide({ dir: 'next', atEdge: true, hasTarget: true, armed: null, now: 1000, ...o });
check('not at the edge: scroll, and any open question is dropped', JSON.stringify(D({ atEdge: false, armed: { dir: 'next', at: 900 } })) === JSON.stringify({ action: 'scroll', armed: null }));
const first = D({});
check('at the edge, the first press only asks', first.action === 'prompt' && first.armed.dir === 'next' && first.armed.at === 1000);
check('the second press inside the window moves on and clears the question', JSON.stringify(D({ armed: first.armed, now: 3000 })) === JSON.stringify({ action: 'step', armed: null }));
check('after the window the second press asks again, it does not move', D({ armed: first.armed, now: 1000 + run.TURN_WINDOW_MS + 1 }).action === 'prompt');
check('a question for the OTHER direction does not count', D({ dir: 'prev', armed: first.armed, now: 2000 }).action === 'prompt');
check('previous on the first song does nothing (no walking out of the service)', D({ dir: 'prev', hasTarget: false }).action === 'none');
check('next on the last song still asks then steps (the step shows the end of the list)', D({ hasTarget: true }).action === 'prompt');
check('a bad direction does nothing', run.turnDecide({ dir: 'up', atEdge: true, hasTarget: true, armed: null, now: 1 }).action === 'none');
check('prompt words', run.edgePromptText({ dir: 'next', title: 'Amazing Grace', isLast: false }) === 'End of song. Next: Amazing Grace \u2014 press again.'
    && /Last song/.test(run.edgePromptText({ dir: 'next', title: null, isLast: true }))
    && /^Start of song\. Previous: X/.test(run.edgePromptText({ dir: 'prev', title: 'X', isLast: false })));

console.log('\n4 — the "press again" note (real service-mode.js)');
const dom = new JSDOM('<!doctype html><body><main class="main-content"></main></body>', { url: 'https://x.test/' });
const G = ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'location', 'history'];
for (const k of G) Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
const ui = await import(pathToFileURL(join(MODULES, 'service-mode.js')).href);
ui.showEdgePrompt({ text: 'End of song. Next: A \u2014 press again.', ms: 50 });
const note = document.getElementById('service-edge-prompt');
check('it is a polite live status and never takes focus or taps', note?.getAttribute('role') === 'status' && note.getAttribute('aria-live') === 'polite' && !note.hasAttribute('tabindex'));
check('it is on the list that every navigation tears down (rule #32)', ui.SERVICE_OVERLAY_IDS.includes('service-edge-prompt'));
ui.teardownServiceUi();
check('teardown removes it', !document.getElementById('service-edge-prompt'));
ui.showEdgePrompt({ text: 'x', ms: 20 });
await new Promise((r) => setTimeout(r, 60));
check('it hides itself after its time', !document.getElementById('service-edge-prompt'));

console.log('\n5 — the real SetList.serviceTurn() on a pretend page');
const { SetList } = await import(pathToFileURL(join(MODULES, 'setlist.js')).href);
document.body.innerHTML = '<div class="page-song" data-song-id="A-1"></div><div id="setlist-song-nav" style="height:0"></div>';
const root = document.documentElement;
let scrollTop = 0; const scrolls = [];
Object.defineProperty(document, 'scrollingElement', { value: root, configurable: true });
Object.defineProperty(root, 'scrollTop', { get: () => scrollTop, set: (v) => { scrollTop = v; }, configurable: true });
Object.defineProperty(root, 'scrollHeight', { value: 2000, configurable: true });
root.scrollTo = (o) => { scrolls.push(o.top); scrollTop = o.top; };
Object.defineProperty(window, 'innerHeight', { value: 800, configurable: true });
let setting = 'screen'; const steps = []; const said = [];
const sl = new SetList({ settings: { get: (k) => (k === 'pedalTurn' ? setting : undefined) }, showToast() {}, router: { navigate() {} } });
let running = { place: 0 };
sl._runningService = () => running;
sl.getNavigation = () => ({ prev: { id: 'P-1', title: 'previous one' }, next: { id: 'N-1', title: 'amazing grace' }, index: 1, position: 2, total: 3, listName: 'Sunday' });
sl.stepInSet = (d) => { steps.push(d); return 'moved'; };
sl._announce = (t) => said.push(t);
check('scrolls a screenful first', sl.serviceTurn('next') === true && scrolls.length === 1 && scrolls[0] > 0 && steps.length === 0);
scrollTop = 1200; /* the very bottom: 2000 - 800 */
check('at the bottom the first press asks, naming the next song, and does not move', sl.serviceTurn('next') === true && steps.length === 0
    && document.getElementById('service-edge-prompt')?.textContent.includes('Amazing Grace') && said.at(-1)?.includes('press again'));
check('the second press moves on, once', sl.serviceTurn('next') === true && steps.join() === 'next' && !document.getElementById('service-edge-prompt'));
scrollTop = 0;
check('previous at the top asks first', sl.serviceTurn('prev') === true && steps.length === 1 && /Previous: Previous One/.test(document.getElementById('service-edge-prompt')?.textContent || ''));
check('and the second press goes back', sl.serviceTurn('prev') === true && steps.join() === 'next,prev');
scrollTop = 1200;
sl.serviceTurn('next'); sl.serviceTurn('next', { repeat: true });
check('a held key (repeat) is swallowed, not counted as the second press', steps.join() === 'next,prev' && document.getElementById('service-edge-prompt'));
sl.renderSongNavigation = SetList.prototype.renderSongNavigation;
sl._turnArmed = null; ui.teardownServiceUi();
setting = 'section';
check('Settings "verse by verse" hands the key back (returns false, nothing moves)', sl.serviceTurn('next') === false);
setting = 'screen'; running = null;
check('no running service: not ours', sl.serviceTurn('next') === false);
running = { place: 0 };
document.body.insertAdjacentHTML('beforeend', '<div id="service-list-sheet"></div>');
check('a dialog open: not ours', sl.serviceTurn('next') === false);
document.getElementById('service-list-sheet').remove();
check('a bad direction is not ours', sl.serviceTurn('sideways') === false);

console.log('\n6 — every door goes through it (read from the tree)');
function walk(dir, out = []) {
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) { if (name !== 'vendor') walk(p, out); } else if (name.endsWith('.js')) out.push(p);
    }
    return out;
}
const files = walk(JS).map((p) => ({ rel: relative(JS, p).split('\\').join('/'), src: strip(read(p)) }));
const callers = files.filter((f) => /\.jumpToSection\(/.test(f.src));
check('there are callers of jumpToSection to check', callers.length >= 2, callers.map((f) => f.rel).join());
for (const f of callers) {
    const turn = f.src.search(/serviceTurn\??\.?\(/);
    const jump = f.src.indexOf('.jumpToSection(');
    check(`${f.rel} asks serviceTurn() before it jumps by verse`, turn >= 0 && turn < jump, `serviceTurn@${turn} jump@${jump}`);
}
const turners = files.filter((f) => /serviceTurn\??\.?\(/.test(f.src) && f.rel !== 'modules/setlist.js').map((f) => f.rel).sort();
check('only app.js (keys) and midi-input.js (pedal) call serviceTurn', JSON.stringify(turners) === JSON.stringify(['app.js', 'modules/midi-input.js']), turners.join());
const app = files.find((f) => f.rel === 'app.js').src;
check('app.js maps keys with the one pure function, ahead of the arrow block and the shortcuts setting',
    app.indexOf('serviceKeyDirection(e)') > 0 && app.indexOf('serviceKeyDirection(e)') < app.indexOf("e.key === 'ArrowLeft' || e.key === 'ArrowRight'")
    && app.indexOf('serviceKeyDirection(e)') < app.indexOf("get('keyboardShortcuts') === false"));
check('Space on a focused button is left to the button', /e\.key === ' '[\s\S]{0,200}closest\('button, a\[href\]/.test(app));
const sSrc = files.find((f) => f.rel === 'modules/setlist.js').src;
const tm = /^    serviceTurn\(direction, opts = \{\}\) \{/m.exec(sSrc);
const tBody = tm ? sSrc.slice(tm.index, tm.index + 3500) : '';
check('serviceTurn gives way to the Settings choice, and to Present', /get\??\.?\('pedalTurn'\) === 'section'/.test(tBody) && /presentation-overlay/.test(tBody));
check('serviceTurn changes song only through stepInSet (the one route), and makes no network call', /this\.stepInSet\(direction\)/.test(tBody) && !/fetch\(|XMLHttpRequest|router\.navigate/.test(tBody));
check('the armed question is cleared on every navigation, after the teardown (rule #32)', /teardownServiceUi\(\);\s*this\._turnArmed = null;/.test(sSrc));

console.log('\n7 — the Settings choice (page, code and default agree)');
const settingsJs = strip(read(join(MODULES, 'settings.js')));
const settingsPhp = read(join(PUB, 'includes', 'pages', 'settings.php'));
const selId = (/getElementById\('(setting-pedal-turn)'\)/.exec(settingsJs) || [])[1];
const optVals = [...(new RegExp(`id="${selId}"[\\s\\S]*?</select>`).exec(settingsPhp)?.[0] || '').matchAll(/<option value="([^"]+)"/g)].map((m) => m[1]);
check('the page has the control the code looks for', !!selId && optVals.length > 0);
check('its choices are exactly screen and section', JSON.stringify(optVals) === JSON.stringify(['screen', 'section']), optVals.join());
check('the default is screen (D-038 item 4)', /pedalTurn:\s*'screen'/.test(settingsJs));
check('serviceTurn reads the same key the control writes', /set\('pedalTurn'/.test(settingsJs) && /get\??\.?\('pedalTurn'\)/.test(tBody));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
