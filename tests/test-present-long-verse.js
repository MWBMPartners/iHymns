/**
 * iHymns — Present: a long verse fits the screen, and a slide is not labelled with the
 * language badge (#2080)
 *
 * ELI5: a ten-line verse becomes two slides, the slide is called "Verse 1" (not
 * "Verse 1 Spanish"), and if words still do not fit they can be scrolled. The real Present
 * overlay runs on a pretend page; the style rules and the page templates are read from the
 * tree (a pretend page cannot measure text, so a real projector still has to be looked at).
 *
 * MUTATION PROOFS are listed in the commit message.
 *
 *   node tests/test-present-long-verse.js
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = process.env.PUB_ROOT || join(here, '..', 'appWeb', 'public_html');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}
for (const k of ['requestAnimationFrame', 'cancelAnimationFrame']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k].bind(dom.window), configurable: true, writable: true });
}
const present = await import(pathToFileURL(join(PUB, 'js', 'modules', 'present-mode.js')).href);

const lines = (n, p) => Array.from({ length: n }, (_, i) => `<p class="lyric-line">${p}${i + 1}</p>`).join('');
const comp = (label, n, p, attr) => `<div class="lyric-component"${attr ? ` data-label="${label}"` : ''}>`
    + `<div class="lyric-label">${label}<span class="badge">Spanish</span></div>${lines(n, p)}</div>`;
const label = () => document.querySelector('.present-label').textContent;
const words = () => document.querySelector('.present-lyrics').textContent.split('\n');
const counter = () => document.querySelector('.present-counter').textContent;
const next = () => document.querySelector('.present-next').click();

document.body.innerHTML = `<div class="page-song">${comp('Verse 1', 10, 'a', true)}${comp('Chorus', 4, 'c', false)}</div>`;
present.openPresentMode();
check('a ten-line verse becomes 5 + 5', words().length === 5 && counter() === '1 / 3', `${words().length} lines, ${counter()}`);
check('its name carries no language badge', label() === 'Verse 1 (1/2)', label());
next();
check('the second half follows, with nothing lost', words().join() === 'a6,a7,a8,a9,a10' && label() === 'Verse 1 (2/2)', words().join());
next();
check('a page without data-label still drops the badge', label() === 'Chorus', label());
check('a short section is one slide', words().length === 4 && counter() === '3 / 3');
const box = document.querySelector('.present-lyrics');
Object.defineProperty(box, 'clientHeight', { value: 200, configurable: true });
let top = 0;
Object.defineProperty(box, 'scrollTop', { get: () => top, set: (v) => { top = Math.max(0, v); }, configurable: true });
document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
check('Down scrolls a slide that does not fit', top === 100, String(top));
document.querySelector('.present-prev').click();
check('a new slide starts at the top', top === 0, String(top));
present.closePresentMode();

check('8 lines stay together, 9 split 5 + 4, 17 split in three',
    present.splitSlideLines(Array(8).fill('x')).length === 1
    && present.splitSlideLines(Array(9).fill('x')).map((c) => c.length).join() === '5,4'
    && present.splitSlideLines(Array(17).fill('x')).map((c) => c.length).join() === '6,6,5'
    && present.splitSlideLines([]).length === 1);

/* A round's slide follows the LAST part of its section. */
document.body.innerHTML = `<div class="page-song">${comp('Verse 1', 10, 'a', true).replace('class="lyric-line">a1<', 'class="lyric-line" data-line-id="1">a1<')}</div>`;
document.querySelector('.page-song').dataset.voiceRounds = JSON.stringify([{ id: 1, kind: 'round', label: 'Round', lineIds: [1], voices: [{ number: 1 }, { number: 2, entryLines: 1 }] }]);
present.openPresentMode();
const seen = [label()];
next(); seen.push(label());
next(); seen.push(label());
check('the round slide comes after both halves', seen.join('|') === 'Verse 1 (1/2)|Verse 1 (2/2)|Round', seen.join('|'));
present.closePresentMode();

console.log('\nthe style rules');
const css = readFileSync(join(PUB, 'css', 'app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const rules = [...css.matchAll(/\.presentation-overlay \.present-lyrics\s*\{([^}]*)\}/g)].map((m) => m[1]);
check('the words scroll rather than run off the screen', /overflow-y:\s*auto/.test(rules[0] || '') && /min-height:\s*0/.test(rules[0] || '') && /max-height:\s*100%/.test(rules[0] || ''));
check('every size follows the screen height as well as the width', rules.length >= 2 && rules.every((r) => /font-size:\s*clamp\([^;]*vh/.test(r)), String(rules.length));

console.log('\nevery page that draws a section (found in the tree)');
function walk(d) {
    return readdirSync(d).flatMap((n) => {
        const p = join(d, n);
        if (n === 'vendor' || n === 'node_modules') { return []; }
        return statSync(p).isDirectory() ? walk(p) : (/\.(js|php)$/.test(n) ? [p] : []);
    });
}
let sites = 0;
for (const file of walk(PUB)) {
    const src = readFileSync(file, 'utf8');
    for (const m of src.matchAll(/class="lyric-component [\s\S]{0,300}?role="group"[^\n]*/g)) {
        sites++;
        check(`${file.slice(PUB.length + 1)} gives its section a data-label`, /data-label=/.test(m[0]));
    }
}
check('the two known sites were found', sites >= 2, String(sites));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
