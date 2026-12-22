/**
 * iHymns — one route for "previous / next song" (#2305, D-037, plan W1a)
 *
 * Swipe, the arrow keys, the set list bar and the songbook's own links used
 * to be four separate ways of changing song, and two of them both listened
 * for the arrow keys, so one press could move twice. Now there is ONE route:
 * `navigateSongDirection()` in app.js asks the set list first and falls back
 * to the songbook. This test derives, from the files in js/ (not from a list
 * typed here), every place that touches those controls and fails if one goes
 * around the route.
 *
 * Overlays that really do own the arrow keys are named in OVERLAY_OWNERS,
 * each with its reason; the test also proves the reason still holds.
 *
 *   node tests/test-song-direction-funnel.js
 *
 * JS_ROOT (env) points the scan at a copy of js/ — used to prove, without
 * touching the real tree, that breaking the route turns this red.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, relative } from 'node:path';
import { stripBlockComments } from './lib/strip-source.js';

const here = dirname(fileURLToPath(import.meta.url));
const JS_ROOT = process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js');

let passed = 0, failed = 0;
const failures = [];
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; failures.push(`${label}${detail ? ` — ${detail}` : ''}`); console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

/** Source with block comments and whole-line // comments removed. */
function code(src) {
    return stripBlockComments(src).split('\n').filter((l) => !/^\s*\/\//.test(l)).join('\n');
}

function walk(dir, out = []) {
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) { if (name !== 'vendor') walk(p, out); }
        else if (name.endsWith('.js')) out.push(p);
    }
    return out;
}

const files = walk(JS_ROOT).map((p) => ({ rel: relative(JS_ROOT, p).split('\\').join('/'), src: code(readFileSync(p, 'utf8')) }));
const ROUTE = 'app.js';

/* Files that own the arrow keys for a reason of their own. */
const OVERLAY_OWNERS = {
    'modules/present-mode.js': 'the Present overlay steps slides with the arrow keys; app.js stands aside while .presentation-overlay is open (#2065)',
    'modules/service-run.js': 'only the pure key-to-direction map for the service\'s two-level controls (serviceKeyDirection); it moves nothing. app.js calls it first and, when the press is not the service\'s, falls through to navigateSongDirection() (#2305 W2b)',
    'modules/setlist.js': 'arrow keys on a focused arrangement chip move that chip (keyboard convenience for reordering, WCAG 2.5.7); the handler is on the chip and prevents default, and app.js stands aside for a handled key',
};

console.log('1 — nothing but the route reads the song page\'s Previous / Next links');
for (const needle of ['data-song-nav', '.song-navigation']) {
    const users = files.filter((f) => f.src.includes(needle)).map((f) => f.rel);
    check(`'${needle}' is used only by app.js`, users.every((u) => u === ROUTE), users.join(', '));
}

console.log('\n2 — every caller of navigateSongDirection( is a known door');
const callers = files.filter((f) => /navigateSongDirection\s*\(/.test(f.src)).map((f) => f.rel).sort();
check('callers are app.js (keys) and modules/gestures.js (swipe) only',
    JSON.stringify(callers) === JSON.stringify(['app.js', 'modules/gestures.js']), callers.join(', '));
const gest = files.find((f) => f.rel === 'modules/gestures.js');
check('swipe calls it for both directions',
    !!gest && /navigateSongDirection\('next'\)/.test(gest.src) && /navigateSongDirection\('prev'\)/.test(gest.src));

console.log('\n3 — every file that handles ArrowLeft / ArrowRight is the route or a named overlay owner');
const arrowFiles = files.filter((f) => /ArrowLeft|ArrowRight/.test(f.src)).map((f) => f.rel).sort();
for (const rel of arrowFiles) {
    check(`${rel} is the route or a named overlay owner`, rel === ROUTE || rel in OVERLAY_OWNERS,
        'a new arrow-key handler must go through navigateSongDirection() or be named in OVERLAY_OWNERS with a reason');
}
for (const rel of Object.keys(OVERLAY_OWNERS)) {
    check(`overlay owner ${rel} still handles the arrow keys (entry not stale)`, arrowFiles.includes(rel));
}
const docKeydown = files.filter((f) => /document\.addEventListener\(\s*['"]keydown['"]/.test(f.src)).map((f) => f.rel);
for (const f of files) {
    if (f.rel === ROUTE || f.rel in OVERLAY_OWNERS) continue;
    const re = /document\.addEventListener\(\s*['"]keydown['"][\s\S]{0,4000}?(?=document\.addEventListener\(|$)/g;
    let m, bad = false;
    while ((m = re.exec(f.src))) if (/ArrowLeft|ArrowRight/.test(m[0])) bad = true;
    check(`${f.rel}: no document keydown listener handles the arrows`, !bad);
}
check('the old second listener is gone', !files.some((f) => /_bindPlaylistKeys/.test(f.src)));

console.log('\n4 — the owners\' reasons still hold');
const app = files.find((f) => f.rel === ROUTE).src;
const stand = /_arrowKeyIsForSomeoneElse\s*\(e\)\s*\{[\s\S]*?\n    \}/.exec(app);
check('app.js has the stand-aside check', !!stand);
check('it stands aside for .presentation-overlay (Present owns the arrows)', !!stand && /\.presentation-overlay/.test(stand[0]));
check('it stands aside for an already-handled key (arrangement chips)', !!stand && /e\.defaultPrevented/.test(stand[0]));
check('it leaves modifier combos and text entry alone', !!stand && /e\.altKey \|\| e\.ctrlKey \|\| e\.metaKey/.test(stand[0]) && /isContentEditable/.test(stand[0]) && /TEXTAREA/.test(stand[0]));
const sl = files.find((f) => f.rel === 'modules/setlist.js').src;
const chipAt = sl.indexOf("'ArrowLeft'");
check('setlist.js arrow handling sits on an arrangement chip', chipAt > 0 && /arrangement-strip-chip/.test(sl.slice(Math.max(0, chipAt - 400), chipAt)));
check('present-mode.js binds its own arrows only while its overlay exists',
    /presentation-overlay/.test(files.find((f) => f.rel === 'modules/present-mode.js').src));

console.log('\n5 — the route itself');
const setArrow = app.indexOf("document.getElementById('setlist-song-nav')");
const settingGate = app.indexOf("get('keyboardShortcuts') === false");
check('the set\'s arrow branch runs BEFORE the "keyboard shortcuts" setting, so it works with it off',
    setArrow > 0 && settingGate > 0 && setArrow < settingGate, `set branch at ${setArrow}, setting gate at ${settingGate}`);
const branch = app.slice(setArrow, setArrow + 600);
check('that branch navigates through navigateSongDirection() and returns (so a press moves once)',
    /navigateSongDirection\(/.test(branch) && /return;/.test(branch.slice(branch.indexOf('navigateSongDirection('))));
const caseAt = app.indexOf("case 'ArrowRight':");
check('the songbook arrow case also goes through navigateSongDirection()',
    caseAt > 0 && /navigateSongDirection\(/.test(app.slice(caseAt, caseAt + 900)));
const fn = /navigateSongDirection\s*\(direction\)\s*\{[\s\S]*?\n    \}/.exec(app);
check('found navigateSongDirection()', !!fn);
check('it asks the set list (stepInSet) BEFORE reading the songbook links',
    !!fn && fn[0].indexOf('stepInSet') > 0 && fn[0].indexOf('stepInSet') < fn[0].indexOf('data-song-nav'));
check('a set list answer ends the call, so the songbook is not also followed', !!fn && /if \(inSet\) return;/.test(fn[0]));
check('the set list side is one method, stepInSet()', /^\s{4}stepInSet\s*\(direction\)\s*\{/m.test(sl));

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) { for (const f of failures) console.error(`  - ${f}`); process.exit(1); }
console.log('\nAll song direction funnel assertions passed.');
