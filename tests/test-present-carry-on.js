/**
 * iHymns — Present carries on through a service (#2305, D-037, plan phase W3)
 *
 * ELI5: in a running service, pressing Next after the last slide of a song in
 * Present shows a "Next song: …" title slide; pressing Next again closes
 * Present, moves the set on and opens Present again on the next song. This
 * test runs the REAL pure rules, the REAL Present overlay and the REAL
 * SetList._presentCarryOn() on a pretend page, then reads the tree for the
 * wiring that has to stay (the provider, the one-use request, the teardown).
 *
 * MUTATION PROOFS (break, see red, restore) are listed in the commit message.
 *
 *   node tests/test-present-carry-on.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const MODULES = join(process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js'), 'modules');
const read = (n) => readFileSync(join(MODULES, n), 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

console.log('1 — the pure rules (real service-run.js)');
const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);
const order = run.buildRunningOrder(['A', 'B', 'A', 'C'], { A: 'Alpha', B: 'Bravo', C: 'Charlie' });
check('the slide names the song in the NEXT slot', run.carryOnSlide(order, 0)?.text === 'Bravo' && run.carryOnSlide(order, 0).songId === 'B');
check('a repeated song is followed by what really comes next, not its first copy\'s neighbour', run.carryOnSlide(order, 2)?.text === 'Charlie' && run.carryOnSlide(order, 2).index === 3);
check('the last slot has no title slide', run.carryOnSlide(order, 3) === null);
check('a bad place has none', run.carryOnSlide(order, -1) === null && run.carryOnSlide(order, 9) === null && run.carryOnSlide(null, 0) === null);
check('a title-less song falls back to its id', run.carryOnSlide(run.buildRunningOrder(['A', 'Z-9']), 0).text === 'Z-9');
check('a fresh request counts', run.carryOnPending(1000, 1000 + run.CARRY_ON_WINDOW_MS) === true);
check('an old one does not', run.carryOnPending(1000, 1001 + run.CARRY_ON_WINDOW_MS) === false);
check('a missing or future one does not', run.carryOnPending(null, 5) === false && run.carryOnPending(9, 5) === false);
check('the announcement says what to press', /Next song: Bravo\. Press Next/.test(run.carryOnAnnounceText({ text: 'Bravo' })));

console.log('\n2 — the real Present overlay on a pretend page');
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}
for (const k of ['requestAnimationFrame', 'cancelAnimationFrame']) Object.defineProperty(globalThis, k, { value: dom.window[k].bind(dom.window), configurable: true, writable: true });
const present = await import(pathToFileURL(join(MODULES, 'present-mode.js')).href);
const page = (id, verses) => {
    document.body.innerHTML = `<div class="page-song" data-song-id="${id}">${verses.map((v, i) =>
        `<div class="lyric-component"><span class="lyric-label">Verse ${i + 1}</span><div class="lyric-line">${v}</div></div>`).join('')}</div>`;
};
const label = () => document.querySelector('.present-label')?.textContent;
const lyrics = () => document.querySelector('.present-lyrics')?.textContent;
const nextBtn = () => document.querySelector('.present-next');
const counter = () => document.querySelector('.present-counter')?.textContent;

page('A', ['one', 'two']);
present.setPresentCarryOnProvider(null);
present.openPresentMode();
nextBtn().click();
check('without a provider the last slide stays last (Next disabled)', nextBtn().disabled === true && lyrics() === 'two');
present.closePresentMode();

let went = 0;
present.setPresentCarryOnProvider(() => ({ title: 'Bravo', go: () => { went++; } }));
present.openPresentMode();
check('opens on the first slide of the song, counted "1 / 2"', lyrics() === 'one' && counter() === '1 / 2');
nextBtn().click();
check('the last real slide still counts "2 / 2"', counter() === '2 / 2' && nextBtn().disabled === false);
nextBtn().click();
check('Next after the last slide shows the "Next song" title slide', label() === 'Next song' && lyrics() === 'Bravo');
check('the title slide is not counted and Next stays usable', counter() === '' && nextBtn().disabled === false);
document.querySelector('.present-prev').click();
check('Previous goes back to the last slide of the song', lyrics() === 'two' && counter() === '2 / 2');
nextBtn().click();
check('nothing has moved the set yet', went === 0 && present.isPresentModeOpen());
nextBtn().click();
check('Next on the title slide closes Present and moves the set on, once', went === 1 && !present.isPresentModeOpen() && !document.querySelector('.presentation-overlay'));

present.setPresentCarryOnProvider(() => { throw new Error('boom'); });
present.openPresentMode();
check('a provider that throws leaves Present working with no title slide', present.isPresentModeOpen() && (nextBtn().click(), nextBtn().click(), nextBtn().disabled === true));
present.closePresentMode();
present.setPresentCarryOnProvider(() => ({ title: '', go() {} }));
present.openPresentMode();
nextBtn().click(); nextBtn().click();
check('an answer with no title adds no slide', nextBtn().disabled === true);
present.closePresentMode();

console.log('\n3 — the one-use "open Present again" request');
check('nothing waiting → nothing opens', present.consumePresentReopen(5) === false);
present.requestPresentReopen(1000);
check('a fresh request is taken once', present.consumePresentReopen(2000) === true && present.consumePresentReopen(2000) === false);
present.requestPresentReopen(1000);
check('an old request is refused', present.consumePresentReopen(1000 + run.CARRY_ON_WINDOW_MS + 5) === false);

console.log('\n4 — the real SetList._presentCarryOn()');
const { SetList } = await import(pathToFileURL(join(MODULES, 'setlist.js')).href);
page('A-1', ['x']);
const sl = new SetList({ settings: { get() {} }, showToast() {}, router: { navigate() {} } });
let svc = { place: 0 };
sl._runningService = () => svc;
let nav = { next: { id: 'B-2', title: 'amazing grace', index: 1 }, prev: null, index: 0, position: 1, total: 2, listName: 'S' };
sl.getNavigation = () => nav;
const steps = [];
sl.stepInSet = (d) => { steps.push(d); return 'moved'; };
const carry = sl._presentCarryOn();
check('in a service it names the next song in title case', carry?.title === 'Amazing Grace');
carry.go();
check('go() moves the set through stepInSet (the one route) and asks for a re-open', steps.join() === 'next' && present.consumePresentReopen() === true);
sl.stepInSet = () => 'end';
sl._presentCarryOn().go();
check('if the set did not move, no re-open is asked for', present.consumePresentReopen() === false);
svc = null;
check('no running service → no carrying on', sl._presentCarryOn() === null);
svc = { place: 0 }; nav = { ...nav, next: null };
check('last song → no carrying on', sl._presentCarryOn() === null);
nav = null;
check('no place in a set → no carrying on', sl._presentCarryOn() === null);

console.log('\n5 — the wiring (read from the tree)');
const pm = strip(read('present-mode.js'));
const sls = strip(read('setlist.js'));
check('present-mode.js never imports setlist.js (no loop, Present works without a set)', !/from\s+['"]\.\/setlist\.js['"]/.test(pm));
check('setlist.js registers the provider in init()', /init\(\)\s*\{[\s\S]{0,400}setPresentCarryOnProvider\(\(\)\s*=>\s*this\._presentCarryOn\(\)\)/.test(sls));
const rsn = sls.slice(sls.indexOf('renderSongNavigation() {'));
const idxTear = rsn.indexOf('teardownServiceUi()');
const idxTake = rsn.indexOf('consumePresentReopen()');
const idxFirstReturn = rsn.indexOf('return;');
check('the request is taken once, before any early return of the bar code', idxTear >= 0 && idxTear < idxTake && idxTake < idxFirstReturn);
check('Present is re-opened only when a service is running', /if\s*\(reopenPresent\s*&&\s*service\)\s*\{?\s*openPresentMode\(\)/.test(rsn));
check('Next on the title slide closes first, then calls go()', /kind\s*===\s*'carry'\)\s*\{[\s\S]{0,400}close\(\);[\s\S]{0,120}carryOn\.go\(\)/.test(pm));
check('the title slide is never counted in "N / M"', /slides\.filter\(\(x\) => x\.kind !== 'carry'\)\.length/.test(pm));
check('no script element is made by the new code (rule #30)', !/createElement\(\s*['"]script['"]/.test(pm) && !/createElement\(\s*['"]script['"]/.test(sls));
check('no raw fetch added (rule #31)', !/\bfetch\(/.test(pm));
check('new carry text goes to the screen as text, never innerHTML', !/lyricsEl\.innerHTML/.test(pm));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
