/**
 * iHymns — set bar and end screen touch targets and teardown (#2305, plan phase W1b)
 *
 * ELI5: every button a person taps while following a set list must be at least
 * 44 pixels tall and wide (about a fingertip), titles must be allowed two
 * lines, and the end-of-list screen must remove itself first on every
 * navigation so it can never be left over another page (rule #32).
 *
 * Nothing is typed in by hand: the button class names are read from what the
 * set list module really writes into the page, then looked up in app.css.
 *
 *   node tests/test-service-touch-targets.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const JS = join(here, '..', 'appWeb', 'public_html', 'js');
const setlistSrc = readFileSync(join(JS, 'modules', 'setlist.js'), 'utf8');
const cssSrc = readFileSync(join(here, '..', 'appWeb', 'public_html', 'css', 'app.css'), 'utf8');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}
const stripBlock = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));

/** Pixel value of a CSS length (px, or rem/em at 16px); null when not a length. */
function px(v) {
    const m = /^(-?\d*\.?\d+)(px|rem|em)$/.exec(String(v).trim());
    if (!m) return null;
    return m[2] === 'px' ? parseFloat(m[1]) : parseFloat(m[1]) * 16;
}
/** Every declaration of `prop` in every rule whose selector list contains exactly `.cls` as its last compound. */
function declsFor(css, cls, prop) {
    const out = [];
    const re = /([^{}]+)\{([^{}]*)\}/g;
    let m;
    while ((m = re.exec(css))) {
        const sels = m[1].split(',').map((x) => x.trim());
        if (!sels.some((x) => x === `.${cls}`)) continue;
        const d = new RegExp(`(?:^|;|\\s)${prop}\\s*:\\s*([^;]+)`).exec(m[2]);
        if (d) out.push(d[1].trim());
    }
    return out;
}

/** Classes the module emits on tappable things, taken from its own text. */
function emittedClasses(src) {
    const code = stripBlock(src);
    const set = new Set();
    for (const m of code.matchAll(/class(?:Name)?=?\s*["'`]([^"'`]*(?:playlist-bar-btn|playlist-bar-exit|setlist-end-btn)[^"'`]*)["'`]/g)) {
        for (const c of m[1].split(/\s+/)) if (/^(playlist-bar-btn|playlist-bar-exit|setlist-end-btn)$/.test(c)) set.add(c);
    }
    return [...set];
}

function assess(css, src) {
    const classes = emittedClasses(src);
    const report = { classes, small: [], titleCut: false };
    for (const c of classes) {
        const h = declsFor(css, c, 'min-height').map(px).filter((x) => x !== null);
        const w = declsFor(css, c, 'min-width').map(px).filter((x) => x !== null);
        if (!(h.length && Math.max(...h) >= 44)) report.small.push(`${c} min-height`);
        if (!(w.length && Math.max(...w) >= 44)) report.small.push(`${c} min-width`);
    }
    /* Titles: no "ch" cut-off on the label, and a two-line clamp. */
    const label = [...css.matchAll(/([^{}]*\.playlist-bar-btn-label[^{}]*)\{([^{}]*)\}/g)].map((m) => m[2]).join(';');
    report.titleCut = /max-width\s*:\s*\d+ch/.test(label) || !/line-clamp\s*:\s*2/.test(label) || /white-space\s*:\s*nowrap/.test(label);
    return report;
}

console.log('1 — which buttons does the module emit?');
const base = assess(cssSrc, setlistSrc);
check('the bar buttons, exit button and end screen buttons are all found in the module',
    ['playlist-bar-btn', 'playlist-bar-exit', 'setlist-end-btn'].every((c) => base.classes.includes(c)), base.classes.join(','));

console.log('\n2 — 44px minimum in both directions');
check('every tappable class has min-height and min-width of at least 44px', base.small.length === 0, base.small.join('; '));

console.log('\n3 — full titles on two lines');
check('the title label is not cut at a few characters and is clamped to two lines', base.titleCut === false);

console.log('\n4 — the end screen tears itself down first (rule #32), keyboard works');
const code = stripBlock(setlistSrc);
function body(src, anchor) {
    const i = src.indexOf(anchor); if (i < 0) return null;
    let d = 0;
    for (let k = src.indexOf('{', i + anchor.length - 1); k < src.length; k++) {
        if (src[k] === '{') d++; else if (src[k] === '}' && --d === 0) return src.slice(i, k + 1);
    }
    return null;
}
function endChecks(src) {
    const render = body(src, 'renderSongNavigation() {');
    const clear = body(src, 'clearPlaylistContext() {');
    const show = body(src, 'showEndScreen() {');
    const firstStmt = render ? render.slice(render.indexOf('{') + 1).trimStart() : '';
    return {
        renderFirst: firstStmt.startsWith('this._removeEndScreen();'),
        clearRemoves: !!clear && /this\._removeEndScreen\(\)/.test(clear),
        routerEveryNav: /setList\??\.renderSongNavigation\(\)/.test(readFileSync(join(JS, 'modules', 'router.js'), 'utf8')),
        fixedOnBody: !!show && /document\.body\.appendChild\(el\)/.test(show),
        trap: !!show && /e\.key !== 'Tab'/.test(show) && /e\.shiftKey/.test(show),
        escape: !!show && /e\.key === 'Escape'/.test(show),
        dialog: !!show && /role', 'dialog'/.test(show) && /aria-modal/.test(show),
        fixedCss: /\.setlist-end-screen\s*\{[^}]*position\s*:\s*fixed/.test(stripBlock(cssSrc)),
    };
}
const e = endChecks(code);
check('renderSongNavigation() removes the end screen as its FIRST statement', e.renderFirst);
check('clearPlaylistContext() removes it too', e.clearRemoves);
check('the router calls the render method on every navigation', e.routerEveryNav);
check('the overlay is a fixed element on <body>', e.fixedOnBody && e.fixedCss);
check('keyboard: Tab is trapped (both directions)', e.trap);
check('keyboard: Escape closes it', e.escape);
check('it is announced as a modal dialog', e.dialog);

console.log('\n5 — MUTATION PROOF (each check can fail; copies in memory only)');
function flips(name, mutateCss, mutateSrc, pick) {
    const css = mutateCss ? mutateCss(cssSrc) : cssSrc;
    const src = mutateSrc ? mutateSrc(setlistSrc) : setlistSrc;
    const changed = css !== cssSrc || src !== setlistSrc;
    const r = pick(css, src);
    check(`MUTATION: ${name}`, changed && r === true);
}
flips('a 40px bar button is caught',
    (c) => c.replace(/(\.playlist-bar-btn \{[^}]*?)min-height: 44px;/, '$1min-height: 40px;'), null,
    (c, s) => assess(c, s).small.length > 0);
flips('a bar button with no width floor is caught',
    (c) => c.replace(/(\.playlist-bar-btn \{[^}]*?)min-width: 44px;/, '$1'), null,
    (c, s) => assess(c, s).small.length > 0);
flips('the exit button shrinking back is caught',
    (c) => c.replace(/(\.playlist-bar-exit \{[^}]*?)min-height: 44px;/, '$1min-height: 20px;'), null,
    (c, s) => assess(c, s).small.length > 0);
flips('an end screen button without a floor is caught',
    (c) => c.replace(/(\.setlist-end-btn \{[^}]*?)min-height: 44px;/, '$1'), null,
    (c, s) => assess(c, s).small.length > 0);
flips('a new button class with no CSS rule is caught', null,
    (s) => s.replace('class="btn btn-outline-secondary setlist-end-btn" data-end-action="leave"', 'class="btn btn-outline-secondary setlist-end-btn playlist-bar-btn" data-end-action="leave"').replace('setlist-end-btn" data-end-action="back"', 'setlist-end-btn" data-end-action="back"'),
    (c, s) => assess(c.replace(/\.playlist-bar-btn \{[\s\S]*?\n\}/, '.x {}'), s).small.length > 0);
flips('cutting titles at 12 characters again is caught',
    (c) => c.replace('.playlist-bar-btn-label {', '.playlist-bar-btn-label {\n    max-width: 12ch;'), null,
    (c, s) => assess(c, s).titleCut === true);
flips('moving the end-screen teardown out of first place is caught', null,
    (s) => s.replace('this._removeEndScreen();\n        /* Service mode pieces', 'const _x = 1;\n        this._removeEndScreen();\n        /* Service mode pieces'),
    (c, s) => endChecks(stripBlock(s)).renderFirst === false);
flips('removing the Escape key is caught', null,
    (s) => s.replace("e.key === 'Escape'", "e.key === 'Esc'"),
    (c, s) => endChecks(stripBlock(s)).escape === false);
flips('removing the Tab trap is caught', null,
    (s) => s.replace("e.key !== 'Tab'", "e.key !== 'Tabx'"),
    (c, s) => endChecks(stripBlock(s)).trap === false);

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
console.log('\nAll service touch target assertions passed.');
