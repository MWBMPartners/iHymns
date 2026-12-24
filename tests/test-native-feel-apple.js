/**
 * tests/test-native-feel-apple.js - keep the Apple apps feeling like Apple apps (#2305, plan phase A7)
 *
 * ELI5: docs/standards/native-feel-apple.md lists what makes an iPhone / iPad / Mac / Watch / TV app
 * feel at home (text that grows with the person's text size, buttons VoiceOver can read, buttons big
 * enough for a finger, motion that stops when the person asks, colours that follow Dark Mode). This
 * test checks the parts a machine can check by reading the Swift source as text (Swift cannot be
 * compiled in this sandbox). The rest is checked by eye on real devices (the list in the standard).
 *
 * NOTHING IS A TYPED FILE LIST: every Swift file under appApple/ (not tests) is found by walking the
 * tree, so a new screen is covered the day it is written (CLAUDE.md rule #34).
 *
 * THE RULES (numbers match the standard)
 *   A1  no fixed font size: text uses a text style (.body, .headline ...) so it follows Dynamic Type
 *   A2  an icon-only Button has an accessibility label (VoiceOver would read nothing useful)
 *   A3  a Button never fixes its height or minHeight under 44 points
 *   A4  a file that animates (withAnimation, .animation, .transition) respects Reduce Motion
 *   A5  colours come from the theme: no Color(red:...) outside IHDesign, no hard black/white text
 *   T1  (Apple TV, X1 #2349) every Button in a TV view has a name VoiceOver can read: a text title, a
 *       Label, or an accessibility label (stricter than A2: a Button wrapping a custom tile needs one too)
 *   T2  every single animation in a TV view reads Reduce Motion right beside it (A4 only asks the file to
 *       mention it somewhere)
 *   T3  the TV screens keep their accessibility features: VoiceOver puts the strip up, first focus is set,
 *       the section is announced (never the words), "Larger Text" uses the ONE text-size value
 *   T4  no TV view keeps its own copy of the text size (T0's `textScale` is the only one)
 *   A6  the service screens keep their platform features: Dynamic Type layout switch and keyboard
 *       shortcuts (pager bar), haptics (pager), always-on dimming (Watch), focus (TV)
 *
 * PENDING / ALLOW: a gap the apps do not close YET is in PENDING with the issue that will fix it
 * (every entry must name an issue). A pending entry that now PASSES fails the test ("remove it"), so
 * the list can only shrink. A deliberate exception is in ALLOW with a reason. Nothing in the service /
 * set-list files (SERVICE_FAMILY) may be on either list.
 *
 * MUTATION PROOF: the bottom of this file breaks the input one rule at a time and requires the checker
 * to go red for each (run on every execution).
 *
 *   node tests/test-native-feel-apple.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

/** The files a leader uses mid-service. No pending, no allow. */
const SERVICE_FAMILY = /(Service|Setlist|SongPager|NowSinging)/;

/** Deliberate exceptions: "rule|file-basename" -> reason. */
const ALLOW = {
    'A1|AdaptiveTabShell.swift': 'a 1-point invisible host for keyboard shortcuts; never shown, so size is meaningless',
    'A1|ProjectionCanvasView.swift': 'the big-screen projector draws to a fixed 120 pt and shrinks with minimumScaleFactor; Dynamic Type is a phone setting',
    'A1|TVPairingOverlayView.swift': 'the pairing code is read across a room on a TV; fixed large size by design',
    'A5|TVPairingOverlayView.swift': 'a dark scrim over the TV picture so the code is readable, in every theme',
    'A5|IHColorTokens.swift': 'the theme itself: the one place raw colour numbers belong',
};

/** Gaps not closed yet: "rule|file-basename" -> { issue, reason }. Filled with real issue numbers. */
const PENDING = {
    'A4|LiveFollowingView.swift': { issue: 2321, reason: 'scrolls with withAnimation without reading Reduce Motion' },
    'A4|OnboardingView.swift': { issue: 2321, reason: 'page change animates without reading Reduce Motion' },
    'A1|OnboardingView.swift': { issue: 2322, reason: 'fixed 56 pt icons do not grow with text size' },
};

const problems = [];
const fail = (m) => problems.push(m);

/** Index just after the balanced group that opens at `i` (a `(` or `{`), or -1. */
function balanced(code, i) {
    const open = code[i], close = open === '(' ? ')' : '}';
    let depth = 0;
    for (let k = i; k < code.length; k++) {
        if (code[k] === open) depth++;
        else if (code[k] === close && --depth === 0) return k + 1;
    }
    return -1;
}

/**
 * Every Button as { at, label, whole }: `label` is its label closure, `whole` is the call plus the
 * modifiers chained after it (.frame, .accessibilityLabel ...). Read with balanced brackets so one
 * Button never leaks into the next statement.
 */
function buttons(code) {
    const out = [];
    const re = /\bButton\b/g;
    let m;
    while ((m = re.exec(code))) {
        let i = m.index + m[0].length;
        const skip = () => { while (/\s/.test(code[i] ?? '')) i++; };
        skip();
        let args = '';
        if (code[i] === '(') { const e = balanced(code, i); if (e < 0) continue; args = code.slice(i, e); i = e; skip(); }
        let label = '';
        if (code[i] === '{') {
            const e = balanced(code, i); if (e < 0) continue;
            const first = code.slice(i, e); i = e; skip();
            if (code.startsWith('label:', i)) { i += 6; skip(); const e2 = balanced(code, i); if (e2 < 0) continue; label = code.slice(i, e2); i = e2; }
            else label = /^\(\s*(?:action|role)/.test(args) || args === '' ? (args === '' ? first : first) : '';
        } else continue;
        // a Button("Title") { action } has a text title: the closure is the action, not the label
        if (/^\(\s*["']/.test(args) || /^\(\s*(?:role:[^,]*,\s*)?["']/.test(args)) label = 'Text(';
        // modifiers chained straight after
        for (;;) {
            const mm = /^\s*\.\w+/.exec(code.slice(i));
            if (!mm) break;
            i += mm[0].length;
            if (code[i] === '(') { const e = balanced(code, i); if (e < 0) break; i = e; }
            skip2();
        }
        function skip2() { /* a trailing closure on a modifier */ const t = /^\s*\{/.exec(code.slice(i)); if (t) { const e = balanced(code, i + t[0].length - 1); if (e > 0) i = e; } }
        out.push({ at: m.index, label, whole: code.slice(m.index, i) });
    }
    return out;
}
const lineOf = (code, idx) => code.slice(0, idx).split('\n').length;

/** Find every raw gap: returns [{rule, file, line, why}] before ALLOW / PENDING are applied. */
export function scan(files) {
    const raw = [];
    for (const [file, src] of Object.entries(files)) {
        const code = stripSwift(src);
        const base = file.split('/').pop();
        const add = (rule, idx, why) => raw.push({ rule, file, base, line: lineOf(code, idx), why });

        // A1 fixed font size
        for (const m of code.matchAll(/\.font\(\s*\.(?:system\(\s*size:|custom\()|Font\.system\(\s*size:/g)) {
            add('A1', m.index, 'a fixed font size does not follow Dynamic Type; use a text style');
        }
        // A2 / A3 buttons
        for (const b of buttons(code)) {
            const others = [...b.label.matchAll(/\b([A-Z]\w*)\(/g)].map((x) => x[1]).filter((n) => !['Image', 'HStack', 'VStack', 'ZStack', 'Group', 'Spacer'].includes(n));
            const iconOnly = /Image\(\s*systemName/.test(b.label) && !/\bText\(|\bLabel\(/.test(b.label) && others.length === 0;
            const labelled = /accessibilityLabel|\.help\(|accessibilityHidden/.test(b.whole);
            if (iconOnly && !labelled) add('A2', b.at, 'icon-only Button has no accessibility label');
            for (const h of b.whole.matchAll(/\b(?:min)?[Hh]eight:\s*(\d+(?:\.\d+)?)/g)) {
                if (Number(h[1]) < 44) add('A3', b.at + h.index, `Button height ${h[1]} is under 44 points`);
            }
        }
        // A4 motion
        if (/\bwithAnimation\s*[({]|\.animation\(|\.transition\(/.test(code) && !/accessibilityReduceMotion/.test(code)) {
            const m = code.match(/\bwithAnimation\s*[({]|\.animation\(|\.transition\(/);
            add('A4', m.index, 'animates without reading Reduce Motion (accessibilityReduceMotion)');
        }
        // A5 colour
        if (!/\/IHDesign\//.test(file) || /IHColorTokens/.test(file)) {
            for (const m of code.matchAll(/\b(?:Color|UIColor|NSColor)\(\s*(?:red|hue|white|\.sRGB|\.displayP3)\s*:|#colorLiteral/g)) {
                add('A5', m.index, 'hard-coded colour numbers bypass the theme');
            }
            for (const m of code.matchAll(/\bColor\.(?:black|white)\b|\.foreground(?:Style|Color)\(\s*\.?(?:Color\.)?(?:black|white)\s*\)/g)) {
                // narrow: white text on a badge that has its own fill (.background(...) just before) is a
                // pair by construction, and a Live Activity tint is the system's own card colour.
                const before = code.slice(Math.max(0, m.index - 160), m.index);
                if (/\.background\(/.test(before) || /activityBackgroundTint\(\s*$/.test(code.slice(Math.max(0, m.index - 30), m.index))) continue;
                add('A5', m.index, 'hard black/white text or fill ignores Dark Mode and Increased Contrast');
            }
        }
    }
    return raw;
}

/** Positive checks: features each service screen must keep. */
export function mustHave(files) {
    const need = [
        ['A6', 'ServicePagerBar.swift', /dynamicTypeSize/, 'switches to a stacked layout at accessibility text sizes'],
        ['A6', 'ServicePagerBar.swift', /keyboardShortcut/, 'has keyboard shortcuts for iPad and Mac'],
        ['A6', 'SongPagerView.swift', /sensoryFeedback/, 'gives haptic feedback on a page turn'],
        ['A6', 'WatchServiceView.swift', /isLuminanceReduced/, 'dims for the always-on Watch display'],
        ['A6', 'TVServiceFollowView.swift', /\.focusable\(/, 'is reachable by the tvOS focus engine'],
    ];
    const out = [];
    for (const [rule, base, re, what] of need) {
        const key = Object.keys(files).find((f) => f.endsWith('/' + base));
        if (!key) { out.push(`${rule}: ${base} not found (renamed? update the guard)`); continue; }
        if (!re.test(stripSwift(files[key]))) out.push(`${rule}: ${base} no longer ${what}`);
    }
    return out;
}

/** The Apple TV views, found by walking the tree: a TV*.swift or ProjectionSceneView.swift that draws a View. */
const isTVView = (file, code) => /\/(TV[^/]*|ProjectionSceneView)\.swift$/.test(file) && /:\s*View\b|some View/.test(code);

/** T1, T2, T4 over every TV view in the tree. */
export function tvScan(files) {
    const out = [];
    for (const [file, src] of Object.entries(files)) {
        const code = stripSwift(src);
        if (!isTVView(file, code)) continue;
        for (const b of buttons(code)) {
            // Button("Go") or Button(title) { } is named by its title; Button { } label: { ... } needs a Text, a Label or an accessibility label
            const titled = /^Button\s*\(\s*(?!action\s*:|role\s*:\s*[^,)]*\))/.test(b.whole);
            const named = titled || /\bText\(|\bLabel\(/.test(b.label) || /accessibilityLabel|\.help\(|accessibilityHidden/.test(b.whole);
            if (!named) out.push(`T1: ${file}:${lineOf(code, b.at)} a TV Button has no readable name for VoiceOver`);
        }
        for (const m of code.matchAll(/\bwithAnimation\s*[({]|\.animation\(|\.transition\(/g)) {
            // the line before, the line itself and the line after: a guard just above (guard !reduceMotion) counts, a mention far away does not
            const rows = code.split('\n'), at = lineOf(code, m.index) - 1;
            const near = rows.slice(Math.max(0, at - 1), at + 2).join('\n');
            if (!/reduceMotion/.test(near)) out.push(`T2: ${file}:${lineOf(code, m.index)} a TV animation does not read Reduce Motion right beside it`);
        }
        if (/@(?:State|AppStorage|SceneStorage)[^\n]*\b(?:textScale|textSize|lyricSize|fontScale)\b/.test(code)) {
            out.push(`T4: ${file} keeps its own text size; use ProjectionViewModel.textScale (T0) only`);
        }
    }
    return out;
}

/** T3: what the TV screens must keep, found by file name in the tree. */
export function tvMustHave(files) {
    const need = [
        ['ProjectionSceneView.swift', /accessibilityVoiceOverEnabled/, 'puts the strip up when VoiceOver is on'],
        ['ProjectionSceneView.swift', /stripIsShown\(/, 'decides the strip through TVAccessibilityRules.stripIsShown'],
        ['ProjectionSceneView.swift', /defaultFocus\(/, 'sets where the remote starts (first focus)'],
        ['ProjectionSceneView.swift', /tvProjectionAccessibility\(/, 'announces the section and offers "Read the words"'],
        ['ProjectionSceneView.swift', /TVAccessibilityControls\(/, 'has Larger Text and High Contrast on the strip'],
        ['ProjectionSceneView.swift', /projectionStyle\(handSetHighContrast/, 'lets high contrast be set by hand'],
        ['TVServiceFollowView.swift', /tvProjectionAccessibility\(/, 'announces the section and offers "Read the words"'],
        ['TVServiceFollowView.swift', /TVAccessibilityControls\(/, 'has Larger Text and High Contrast on the strip'],
        ['TVServiceFollowView.swift', /projectionStyle\(handSetHighContrast/, 'lets high contrast be set by hand'],
        ['TVNumberPadView.swift', /defaultFocus\(/, 'sets first focus on the number pad'],
        ['TVNumberPadView.swift', /AccessibilityNotification\.Announcement/, 'announces how many songs match'],
        ['TVAccessibility.swift', /AccessibilityNotification\.Announcement/, 'speaks announcements'],
        ['TVAccessibility.swift', /accessibilityAction\(named:\s*"Read the words"\)/, 'offers "Read the words" on request'],
        ['TVAccessibility.swift', /nextLargerTextScale\([\s\S]*setAppearance\(theme:\s*nil,\s*textScale:/, 'steps Larger Text through the one text-size value'],
        ['TVSettingsRemoteView.swift', /TVHighContrastToggleRow\(/, 'lets high contrast be set from Settings'],
    ];
    const out = [];
    for (const [base, re, what] of need) {
        const key = Object.keys(files).find((f) => f.endsWith('/' + base));
        if (!key) { out.push(`T3: ${base} not found (renamed? update the guard)`); continue; }
        if (!re.test(stripSwift(files[key]))) out.push(`T3: ${base} no longer ${what}`);
    }
    return out;
}

export function runChecks(files) {
    const out = [];
    const raw = scan(files);
    const used = new Set();
    for (const r of raw) {
        const key = `${r.rule}|${r.base}`;
        if (SERVICE_FAMILY.test(r.base)) { out.push(`${r.rule}: ${r.file}:${r.line} ${r.why} (service files may not be on a list)`); continue; }
        if (ALLOW[key]) { used.add(key); continue; }
        if (PENDING[key]) { used.add(key); continue; }
        out.push(`${r.rule}: ${r.file}:${r.line} ${r.why}`);
    }
    for (const [key, v] of Object.entries(PENDING)) {
        if (!Number.isInteger(v.issue) || !v.reason) out.push(`PENDING ${key} needs an issue number and a reason`);
        if (SERVICE_FAMILY.test(key.split('|')[1])) out.push(`PENDING ${key} is a service file; fix it, do not list it`);
        if (!used.has(key)) out.push(`PENDING ${key} now met or file gone: remove it from PENDING`);
    }
    for (const key of Object.keys(ALLOW)) {
        if (!used.has(key)) out.push(`ALLOW ${key} no longer matches anything: remove it`);
        if (SERVICE_FAMILY.test(key.split('|')[1])) out.push(`ALLOW ${key} is a service file; fix it, do not list it`);
    }
    return [...out, ...mustHave(files), ...tvScan(files), ...tvMustHave(files)];
}

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));

if (process.argv[1] && process.argv[1].endsWith('test-native-feel-apple.js')) {
    const real = load();
    let passes = 0, failures = 0;
    const ok = (m) => { passes++; console.log('  ok  ' + m); };
    const no = (m) => { failures++; console.log('  FAIL ' + m); };
    if (process.argv.includes('--scan')) {
        for (const r of scan(real)) console.log(`${r.rule}|${r.base}  ${r.file}:${r.line}  ${r.why}`);
        process.exit(0);
    }
    if (Object.keys(real).length < 100) no(`only ${Object.keys(real).length} Swift files found; the walk is broken`);
    const found = runChecks(real);
    if (found.length) found.forEach(no); else ok('every Apple native-feel rule is met, allowed with a reason, or pending with an issue');

    /* ---- mutation proof: break one thing, the checker must go red ---- */
    const pick = (re) => Object.keys(real).find((f) => re.test(f));
    const bar = pick(/ServicePagerBar\.swift$/), pager = pick(/SongPagerView\.swift$/), watch = pick(/WatchServiceView\.swift$/), tv = pick(/TVServiceFollowView\.swift$/);
    const withSrc = (f, fn) => ({ ...real, [f]: fn(real[f]) });
    const add = (f, extra) => withSrc(f, (s) => s + '\n' + extra + '\n');
    const mutations = [
        ['A1 fixed font in a screen', add(bar, 'struct X { var body: some View { Text("a").font(.system(size: 14)) } }'), /A1/],
        ['A2 unlabelled icon button', add(bar, 'struct X { var body: some View { Button(action: {}) { Image(systemName: "plus") } } }'), /A2/],
        ['A3 small button', add(bar, 'struct X { var body: some View { Button("Go") {}.frame(height: 30) } }'), /A3/],
        ['A4 animation without reduce motion', withSrc(bar, (s) => s + '\nfunc f() { withAnimation { } }\n'), /A4/],
        ['A5 hard colour numbers', add(bar, 'let c = Color(red: 1, green: 0, blue: 0)'), /A5/],
        ['A5 hard white text', add(bar, 'struct X { var body: some View { Text("a").foregroundStyle(.white) } }'), /A5/],
        ['A6 pager bar loses Dynamic Type layout', withSrc(bar, (s) => s.replaceAll('dynamicTypeSize', 'removedThing')), /A6/],
        ['A6 pager bar loses keyboard shortcuts', withSrc(bar, (s) => s.replaceAll('keyboardShortcut', 'removedThing')), /A6/],
        ['A6 pager loses haptics', withSrc(pager, (s) => s.replaceAll('sensoryFeedback', 'removedThing')), /A6/],
        ['A6 watch loses always-on dimming', withSrc(watch, (s) => s.replaceAll('isLuminanceReduced', 'removedThing')), /A6/],
        ['A6 TV loses focus', withSrc(tv, (s) => s.replaceAll('.focusable(', '.removedThing(')), /A6/],
        ['T1 TV button with a custom label and no name', add(pick(/TVHomeView\.swift$/), 'struct X: View { var body: some View { Button { } label: { TVBookTileView(book: b) } } }'), /T1/],
        ['T1 TV icon button with no name', add(pick(/TVNowShowingBar\.swift$/), 'struct X: View { var body: some View { Button { } label: { Image(systemName: "plus") } } }'), /T1/],
        ['T2 TV animation without Reduce Motion beside it', add(pick(/TVShelfRow\.swift$/), 'struct X: View { var body: some View { Text("a").animation(.easeIn, value: 1) } }'), /T2/],
        ['T2 TV transition without Reduce Motion', withSrc(pick(/TVIdleView\.swift$/), (s) => s.replace('.transition(reduceMotion ? .identity : .opacity)', '.transition(.opacity)')), /T2/],
        ['T3 scene stops putting the strip up for VoiceOver', withSrc(pick(/ProjectionSceneView\.swift$/), (s) => s.replaceAll('accessibilityVoiceOverEnabled', 'removedThing')), /T3/],
        ['T3 scene loses first focus', withSrc(pick(/ProjectionSceneView\.swift$/), (s) => s.replaceAll('.defaultFocus(', '.removedThing(')), /T3/],
        ['T3 number pad loses first focus', withSrc(pick(/TVNumberPadView\.swift$/), (s) => s.replaceAll('.defaultFocus(', '.removedThing(')), /T3/],
        ['T3 Larger Text stops using the one text-size value', withSrc(pick(/TVAccessibility\.swift$/), (s) => s.replaceAll('setAppearance(theme: nil, textScale:', 'removedThing(theme: nil, textScale:')), /T3/],
        ['T3 words can no longer be read on request', withSrc(pick(/TVAccessibility\.swift$/), (s) => s.replaceAll('"Read the words"', '"Nothing"')), /T3/],
        ['T3 high contrast cannot be set by hand on the follow screen', withSrc(pick(/TVServiceFollowView\.swift$/), (s) => s.replaceAll('projectionStyle(handSetHighContrast', 'removedThing(handSetHighContrast')), /T3/],
        ['T4 a TV view keeps its own text size', add(pick(/TVHomeView\.swift$/), 'struct X: View { @State private var textScale = 1.0\n var body: some View { Text("a") } }'), /T4/],
        ['comment-only mention does not count (A6)', withSrc(bar, (s) => s.replaceAll('keyboardShortcut', '// keyboardShortcut')), /A6/],
        ['stale PENDING entry (gap fixed, list not shrunk)', withSrc(Object.keys(real).find((f) => f.endsWith('OnboardingView.swift')), (s) => s.replace('.font(.system(size: 56))', '.font(.largeTitle)')), /PENDING A1\|OnboardingView.*remove/],
        ['stale ALLOW entry', withSrc(Object.keys(real).find((f) => f.endsWith('AdaptiveTabShell.swift')), (s) => s.replace('.font(.system(size: 1))', '.font(.caption)')), /ALLOW A1\|AdaptiveTabShell/],
    ];
    for (const [name, mutated, expect] of mutations) {
        const got = runChecks(mutated);
        if (got.some((p) => expect.test(p))) ok(`mutation caught: ${name}`);
        else no(`mutation NOT caught: ${name} (got ${got.length ? got.slice(0, 3).join(' | ') : 'no problems'})`);
    }
    // a white-on-own-fill badge must NOT trip A5 (narrowness)
    const badge = runChecks(add(bar, 'struct Z { var body: some View { Text("a").padding().background(Color.red, in: Capsule()).foregroundStyle(.white) } }'));
    if (badge.some((p) => /A5/.test(p))) no('a white badge on its own fill was flagged'); else ok('white text on its own fill is not flagged');
    // narrowness: a TV button with a text title, one with an accessibility label, and a reduce-motion animation are fine
    const tvGood = runChecks(add(pick(/TVHomeView\.swift$/), 'struct Q: View { @Environment(\\.accessibilityReduceMotion) var reduceMotion\n var body: some View { VStack { Button("Go") { }; Button { } label: { TVBookTileView(book: b) }.accessibilityLabel("Book"); Text("a").animation(reduceMotion ? nil : .easeIn, value: 1) } } }'));
    if (tvGood.some((p) => /^T[124]:/.test(p))) no('a correct TV view was flagged: ' + tvGood.filter((p) => /^T[124]:/.test(p)).join(' | '));
    else ok('a named TV button and a Reduce-Motion-aware animation are not flagged');
    // a correct button must NOT trip A2/A3 (narrowness)
    const good = runChecks(add(bar, 'struct Y { var body: some View { Button { } label: { Image(systemName: "plus") }.accessibilityLabel("Add").frame(minHeight: 44) } }'));
    if (good.some((p) => /^A[23]:/.test(p))) no('a correct labelled 44pt button was flagged');
    else ok('a correct labelled 44-point button is not flagged');
    console.log(`\n${passes} passed, ${failures} failed`);
    process.exit(failures ? 1 : 0);
}
