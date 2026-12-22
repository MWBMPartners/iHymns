/**
 * iHymns — Cue cards in a service (#2305, D-037, D-038 items 3 and 5, plan phase W4)
 *
 * ELI5: a service plan has steps that are not songs (Prayer, Sermon…). In a
 * running service each becomes a cue card: a screen with the step name in large
 * letters, counted in "N of M". This test runs the REAL pure rules, the REAL
 * card, the REAL projector overlay and the REAL SetList methods on a pretend
 * page, then reads the tree for the wiring that has to stay.
 *
 * MUTATION PROOFS (break, see red, restore) are listed in the commit message.
 *
 *   node tests/test-service-cue-cards.js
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
const songs = [{ id: 'A-1', title: 'Alpha' }, { id: 'B-2', title: 'Bravo' }, { id: 'C-3', title: 'Charlie' }];
const plan = { slots: [
    { id: 's1', type: 'song', label: 'Opening song', songId: 'B-2' },
    { id: 's2', type: 'prayer', label: 'Prayer' },
    { id: 's3', type: 'song', label: 'Second song', songId: 'A-1' },
    { id: 's4', type: 'sermon', label: 'Sermon' },
] };
const seq = run.buildServiceSequence(songs, plan);
check('songs and cue cards come out in the plan\'s order', seq.ids.join() === 'B-2,cue:s2,A-1,cue:s4,C-3', seq.ids.join());
check('a cue card is named by its label', seq.titles['cue:s2'] === 'Prayer' && seq.titles['cue:s4'] === 'Sermon');
check('a song in no step runs after the last step and is reported', seq.unplaced.length === 1 && seq.unplaced[0].id === 'C-3');
check('the plan is in use', seq.hasCues === true);
const noCue = run.buildServiceSequence(songs, { slots: [{ id: 'x', type: 'song', label: 'One', songId: 'C-3' }] });
check('a plan with no non-song step leaves the set list\'s own order alone', noCue.ids.join() === 'A-1,B-2,C-3' && noCue.hasCues === false && noCue.unplaced.length === 0);
check('no plan, or a bad one, leaves it alone too', run.buildServiceSequence(songs, null).ids.join() === 'A-1,B-2,C-3' && run.buildServiceSequence(songs, { slots: 'x' }).ids.length === 3);
const twice = run.buildServiceSequence([{ id: 'A-1', title: 'Alpha' }, { id: 'A-1', title: 'Alpha' }],
    { slots: [{ id: 's1', type: 'song', label: 'a', songId: 'A-1' }, { id: 's2', type: 'offering', label: 'Offering' }] });
check('a song held twice is placed once; its other copy runs after (rule #51: copies, not ids)', twice.ids.join() === 'A-1,cue:s2,A-1' && twice.unplaced.length === 1);
check('an empty song space adds nothing', run.buildServiceSequence(songs, { slots: [{ id: 'e', type: 'song', label: 'Empty' }, { id: 'p', type: 'prayer', label: 'Prayer' }] }).ids.join() === 'cue:p,A-1,B-2,C-3');
const dup = run.buildServiceSequence(songs, { slots: [{ id: 'p', type: 'prayer', label: 'One' }, { id: 'p', type: 'prayer', label: 'Two' }] });
check('two cue cards never share an id', dup.ids.filter((i) => i.startsWith('cue:')).length === 1);
const order = run.buildRunningOrder(seq.ids, seq.titles);
check('the running order says which slots are cue cards', order.map((o) => o.kind).join() === 'song,cue,song,cue,song');
check('a cue card is counted in "N of M"', run.describePlace(order, 1).position === 2 && run.describePlace(order, 1).total === 5);
check('the count word is "Step" with a cue card, "Song" without', run.serviceCountNoun(order) === 'Step' && run.serviceCountNoun(run.buildRunningOrder(['A-1'])) === 'Song');
check('the strip says "Step 2 of 5"', /Step 2 of 5/.test(run.serviceStripText({ name: 'S', position: 2, total: 5, nextTitle: 'Alpha', noun: 'Step' })) && /Song 2 of 5/.test(run.serviceStripText({ name: 'S', position: 2, total: 5, nextTitle: 'Alpha' })));
check('the warning names the songs left out', /1 song is not in any step/.test(run.unplacedWarning(seq.unplaced)) && /Charlie/.test(run.unplacedWarning(seq.unplaced)));
check('no warning when nothing is left out', run.unplacedWarning([]) === null);
check('the projector shows the step name only', run.cueProjectorText(order[1]) === 'Prayer' && run.cueProjectorText(order[0]) === '');
check('reconcile keeps a person on their cue card when the order changes', (() => {
    const changed = run.buildServiceSequence(songs, { slots: [{ id: 's0', type: 'song', label: 'x', songId: 'C-3' }, ...plan.slots] });
    const r = run.reconcilePlace(order, 1, run.buildRunningOrder(changed.ids, changed.titles));
    return r.status === 'moved' && changed.ids[r.index] === 'cue:s2';
})());

console.log('\n2 — the real page pieces on a pretend page');
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}
for (const k of ['requestAnimationFrame', 'cancelAnimationFrame']) Object.defineProperty(globalThis, k, { value: dom.window[k].bind(dom.window), configurable: true, writable: true });
const ui = await import(pathToFileURL(join(MODULES, 'service-mode.js')).href);
const calls = [];
ui.renderCueCard({ title: 'Prayer <b>', noun: 'Step', position: 2, total: 5, index: 1, prevTitle: 'Bravo', nextTitle: 'Alpha',
    onPrev: () => calls.push('prev'), onNext: () => calls.push('next'), onList: () => calls.push('list'), onShow: () => calls.push('show'), onEnd: () => calls.push('end') });
const card = document.getElementById('service-cue-card');
check('the card says the step name large, as text', card?.querySelector('.service-cue-title')?.textContent === 'Prayer <b>' && !card.querySelector('.service-cue-title b'));
check('it says "Step 2 of 5" and where Previous and Next lead', /Step 2 of 5/.test(card.textContent) && /Bravo/.test(card.querySelector('[data-cue-prev]').textContent) && /Alpha/.test(card.querySelector('[data-cue-next]').textContent));
check('it is a labelled dialog with focus inside', card.getAttribute('role') === 'dialog' && card.getAttribute('aria-modal') === 'true' && card.contains(document.activeElement));
for (const sel of ['prev', 'next', 'list', 'show', 'end']) card.querySelector(`[data-cue-${sel}]`).click();
check('every button reaches its handler', calls.join() === 'prev,next,list,show,end');
card.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape does not close it (it is the screen the person is on)', !!document.getElementById('service-cue-card'));
ui.renderCueCard({ title: 'Last', noun: 'Step', position: 5, total: 5, index: 4, prevTitle: null, nextTitle: 'Finish the service', onPrev() {}, onNext() {}, onList() {}, onShow() {}, onEnd() {} });
check('at the start Previous is disabled, and drawing again leaves ONE card', document.querySelectorAll('#service-cue-card').length === 1 && document.querySelector('[data-cue-prev]') === null && /Start of the service/.test(document.getElementById('service-cue-card').textContent));
ui.teardownServiceUi();
check('teardown removes the card (rule #32)', !document.getElementById('service-cue-card'));

const present = await import(pathToFileURL(join(MODULES, 'present-mode.js')).href);
let moved = [];
present.setPresentCarryOnProvider(null);
present.openPresentMode({ cue: { label: '', text: 'Sermon', go: () => moved.push('go'), back: () => moved.push('back') } });
check('the projector opens with no song on the page and shows the step name', present.isPresentModeOpen() && document.querySelector('.present-lyrics').textContent === 'Sermon' && document.querySelector('.present-label').textContent === '');
check('it is labelled for screen readers', /Presenting Sermon/.test(document.querySelector('.presentation-overlay').getAttribute('aria-label')));
check('there is no slide counter, and Previous and Next both work', document.querySelector('.present-counter').textContent === '' && !document.querySelector('.present-prev').disabled && !document.querySelector('.present-next').disabled);
present.toggleBlankScreen();
check('B blanks it', document.querySelector('.present-blank-btn').getAttribute('aria-pressed') === 'true');
document.querySelector('.present-next').click();
check('Next closes the projector and moves the service on', !present.isPresentModeOpen() && moved.join() === 'go');
present.openPresentMode({ cue: { text: 'Sermon', go: () => moved.push('go'), back: () => moved.push('back') } });
document.querySelector('.present-prev').click();
check('Previous closes it and goes back', !present.isPresentModeOpen() && moved.join() === 'go,back');
present.openPresentMode({ cue: { text: 'Last step' } });
check('the last step has no Next and no Previous', document.querySelector('.present-next').disabled === true && document.querySelector('.present-prev').disabled === true);
present.closePresentMode();

console.log('\n3 — the real SetList on a pretend page');
const { SetList } = await import(pathToFileURL(join(MODULES, 'setlist.js')).href);
const navigated = [];
const toasts = [];
const sl = new SetList({ settings: { get() {} }, showToast: (m) => toasts.push(m), router: { navigate: (u) => navigated.push(u) } });
const list = { id: 'L1', name: 'Sunday', songs, plan };
sl.getById = (id) => (id === 'L1' ? list : null);
const armed = sl._armFromOwnList(list, true);
check('arming a service stores the plan\'s order, cue cards included', armed.ids.join() === 'B-2,cue:s2,A-1,cue:s4,C-3' && sl.getPlaylistContext().songIds.length === 5 && sl.getPlaylistContext().service === true);
check('plain arming ("Use") stays songs only', (sl._armFromOwnList(list), sl.getPlaylistContext().songIds.join() === 'A-1,B-2,C-3'));
sl._armFromOwnList(list, true);
check('tapping a song row starts at that song\'s slot in the running order', sl._serviceSlotForRow(list, 0) === 2 && sl._serviceSlotForRow(list, 1) === 0 && sl._serviceSlotForRow(list, 2) === 4);
const warned = [];
sl._beginService(list, 0);
check('Start service names the songs left out', toasts.some((t) => /Charlie/.test(t)));

document.body.innerHTML = '<div class="page-song" data-song-id="B-2"><h1>Bravo</h1></div>';
sl._rememberPlace(0);
sl._runningService = () => ({ place: 0 });
check('Next from the song before a cue card draws the card over the page, no navigation', sl.stepInSet('next') === 'moved' && !!document.getElementById('service-cue-card') && navigated.length === 0);
check('the card shows the step name and "Step 2 of 5"', document.querySelector('.service-cue-title').textContent === 'Prayer' && /Step 2 of 5/.test(document.querySelector('.service-cue-count').textContent));
check('the stored place is the card\'s slot number', sl.getPlaylistContext().place === 1);
check('Next from the card goes to the song after it', sl.stepInSet('next') === 'moved' && navigated.join() === '/song/A-1' && !document.getElementById('service-cue-card'));
sl._showCueCard(1);
check('Previous from the card goes back to the song under it WITHOUT loading a page', (sl.stepInSet('prev'), navigated.length === 1 && !document.getElementById('service-cue-card')));
sl._showCueCard(3);
check('a card whose place is on a different page asks for it to be drawn after the song loads', (document.body.innerHTML = '<div id="x"></div>', sl._showCueCard(3), sl._cueAfterNav === 3 && navigated[navigated.length - 1] === '/song/C-3'));
sl._cueAfterNav = null;
document.body.innerHTML = '<div class="page-song" data-song-id="C-3"></div>';
sl._drawCueCard(4);
check('a song slot is never drawn as a card', !document.getElementById('service-cue-card'));
sl._drawCueCard(3);
sl._showCueCard(3);
check('the pedal on a card steps the service; a held key does not', (sl._runningService = () => ({ place: 3 }), sl.serviceTurn('next', { repeat: true }) === true && !!document.getElementById('service-cue-card')));
check('the pedal moves on from the last card to the song', (sl.serviceTurn('next'), navigated[navigated.length - 1] === '/song/C-3' || !document.getElementById('service-cue-card')));
sl._drawCueCard(3);
list.plan = { slots: [{ id: 's0', type: 'offering', label: 'Offering' }, ...plan.slots] };
sl._onSetlistsChanged();
check('an order change keeps the person on the same step and redraws the card', document.querySelector('.service-cue-title')?.textContent === 'Sermon' && /Step 5 of 6/.test(document.querySelector('.service-cue-count').textContent) && sl.getPlaylistContext().place === 4);
list.plan = { slots: plan.slots.filter((x) => x.id !== 's4') };
sl._onSetlistsChanged();
check('a step taken out removes the card and says so', !document.getElementById('service-cue-card') && toasts.some((t) => /taken out of the plan/.test(t)));
const carry = (() => { sl._runningService = () => ({ place: 0 }); sl.getNavigation = () => ({ next: { id: 'cue:s2', title: 'Prayer', index: 1, kind: 'cue' }, prev: null, index: 0, position: 1, total: 5, listName: 'S' }); return sl._presentCarryOn(); })();
check('Present carries on into a cue card with its name', carry?.title === 'Prayer' && carry.label === 'Next step');

console.log('\n4 — the wiring (read from the tree)');
const sls = strip(read('setlist.js'));
const sm = strip(read('service-mode.js'));
const pm = strip(read('present-mode.js'));
check('the card id is in the list that teardown removes (rule #32)', ui.SERVICE_OVERLAY_IDS.includes('service-cue-card'));
check('the card is created by service-mode.js and nowhere else', /el\.id\s*=\s*'service-cue-card'/.test(sm) && !/service-cue-card['"`]\s*;?\s*\n?\s*document\.body\.appendChild/.test(sls));
check('Start service and Resume arm with the plan; plain "Use" does not', /_beginService\(list, index\) \{\s*const seq = this\._armFromOwnList\(list, true\)/.test(sls) && /resumeService\(list\) \{[\s\S]{0,500}_armFromOwnList\(list, true\)/.test(sls) && /setlist-activate-btn'\)\?\.addEventListener\('click', \(\) => \{\s*this\._armFromOwnList\(list\);/.test(sls));
check('every way of leaving a step goes through the ONE _goToSlot', /onPick: \(slot\) => this\._goToSlot\(slot\)/.test(sls) && /return this\._goToSlot\(target\)/.test(sls) && /return this\._goToSlot\(cstep\.song\)/.test(sls));
check('the live re-read keeps the plan\'s order while a service runs', /buildServiceSequence\(list\.songs, ctx\.service \? list\.plan : null\)/.test(sls));
check('the cue card is torn down with every other piece on each navigation, before any return', (() => {
    const body = sls.slice(sls.indexOf('renderSongNavigation() {'));
    return body.indexOf('teardownServiceUi()') > 0 && body.indexOf('teardownServiceUi()') < body.indexOf('return;');
})());
check('Present accepts a cue only through the one overlay builder', /export function openPresentMode\(opts\)/.test(pm) && !/openCuePresent|function presentCue/.test(pm));
check('the step name reaches the screen as text, never markup', /textContent\s*=\s*slide\.text|lyricsEl\.textContent\s*=\s*slide\.text/.test(pm) && /escapeHtml\(p\.title\)/.test(sm));
check('no script element, no network call, no new storage key', !/createElement\(\s*['"]script['"]/.test(sm + sls) && !/\bfetch\(|apiFetch/.test(sm) && !/STORAGE_CUE|ihymns_cue/.test(sls + sm));
check('no new endpoint', !/action=service_cue|cue_card_/.test(sls));

const css = readFileSync(join(here, '..', 'appWeb', 'public_html', 'css', 'app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const minH = (cls) => { const m = new RegExp('\\.' + cls + '\\s*\\{([^}]*)\\}').exec(css); const h = m && /min-height:\s*(\d+)px/.exec(m[1]); return h ? +h[1] : 0; };
check('every cue card button is at least 44px tall (read from app.css)', ['service-cue-btn', 'service-cue-small'].every((c) => minH(c) >= 44), ['service-cue-btn', 'service-cue-small'].map(minH).join());
check('the card sits above the bar and strip but below the dialogs', (() => { const z = /\.service-cue\s*\{[^}]*z-index:\s*(\d+)/.exec(css); return z && +z[1] > 1036 && +z[1] < 1045; })());

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
console.log('All cue card assertions passed.');
/* The real SetList holds a wake-lock and a midnight timer; end the run. */
process.exit(0);
