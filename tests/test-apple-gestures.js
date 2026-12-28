/**
 * tests/test-apple-gestures.js - the Apple app keeps the standard system gestures (#2404, epic #2382)
 *
 * ELI5
 * ----
 * On an iPhone you swipe from the left edge to go back, and pull a sheet down to close it. Three things
 * quietly take those away: hiding the system back button, switching off swipe-down on a sheet, and a full
 * screen cover (which has no swipe-down at all). This guard reads the Swift code and fails if any of those
 * appears without a nearby `gesture-ok: <reason>` comment saying why it is safe. It also checks that the
 * song page's own sideways swipe ignores a drag that starts on the left edge, so it never fights swipe-back.
 *
 * Detailed (rule #34)
 * -------------------
 * Files come from the tree (`appSwiftFiles()`), comments are stripped before searching (a comment that
 * mentions a name never trips it) and the marker is looked for in the RAW text within 3 lines above the
 * hit. Mutation-proven: adding `.navigationBarBackButtonHidden(true)` without a marker, removing the marker
 * from AccountDeleteView, or removing the edge test from SongPagerView each turn this red.
 *
 * Usage: node tests/test-apple-gestures.js
 */
import { appSwiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, cond, detail) {
    if (!cond) { failures++; console.error(`FAIL ${name}${detail ? `: ${detail}` : ''}`); }
    else console.log(`ok   ${name}`);
}

const RISKY = [
    /\.navigationBarBackButtonHidden\(/,
    /\.interactiveDismissDisabled\(/,
    /\.fullScreenCover\(/,
    /\.navigationBarHidden\(/,
    /\.toolbar\(\s*\.hidden\s*,\s*for:\s*\.navigationBar/,
    /\.highPriorityGesture\(\s*DragGesture/,
    /\.gesture\(\s*DragGesture/,
];

/** Returns the risky uses in `raw` that have no `gesture-ok:` comment on the same line or 3 lines above. */
export function unmarked(raw) {
    const code = stripSwift(raw);
    const rawLines = raw.split('\n');
    const bad = [];
    code.split('\n').forEach((line, i) => {
        if (!RISKY.some((re) => re.test(line))) return;
        const window = rawLines.slice(Math.max(0, i - 3), i + 1).join('\n');
        if (!/gesture-ok:\s*\S/.test(window)) bad.push(`line ${i + 1}: ${line.trim()}`);
    });
    return bad;
}

// Self-tests: the detector must be able to fail.
check('selftest: bare back-button hiding is caught', unmarked('x\n.navigationBarBackButtonHidden(true)\n').length === 1);
check('selftest: marker lets it pass', unmarked('// gesture-ok: custom back button below\n.navigationBarBackButtonHidden(true)\n').length === 0);
check('selftest: comment mention is ignored', unmarked('// uses .fullScreenCover( here\n').length === 0);
check('selftest: sheet dismiss lock caught', unmarked('.interactiveDismissDisabled(x)').length === 1);

for (const rel of appSwiftFiles()) {
    if (/\/Tests\//.test(rel)) continue;
    const bad = unmarked(read(rel));
    check(`${rel}: no unmarked gesture-removing modifier`, bad.length === 0, bad.join('; '));
}

const pager = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/SongPagerView.swift'));
check('SongPagerView: song swipe ignores drags from the left edge (onChanged and onEnded)',
    (pager.match(/startLocation\.x\s*>\s*Self\.systemBackEdgeWidth/g) || []).length >= 2);
check('SongPagerView: swipe is simultaneous, never high priority',
    /\.simultaneousGesture\(swipeGesture\)/.test(pager) && !/highPriorityGesture/.test(pager));

const app = stripSwift(read('appApple/Apps/iHymns/Sources/IHymnsApp.swift'));
const navState = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/AppNavigationState+Paths.swift'));
check('Mac: Go menu has a Back item bound to Command-[ that calls goBack and is disabled when nothing is pushed',
    /Button\("Back"\)\s*\{\s*navigationState\?\.goBack\(\)\s*\}\s*\.keyboardShortcut\("\[",\s*modifiers:\s*\.command\)\s*\.disabled\(/.test(app));
check('Mac: Escape is never bound as a menu shortcut (it must keep closing sheets)',
    !/keyboardShortcut\(\s*\.escape/.test(app));
check('AppNavigationState: goBack pops one screen and canGoBack reads the depth',
    /func goBack\(\)[\s\S]*removeLast\(\)/.test(navState) && /var canGoBack: Bool \{ depth\(of: selectedSection\) > 0 \}/.test(navState));

if (failures) { console.error(`${failures} failure(s)`); process.exit(1); }
console.log('all gesture checks passed');
