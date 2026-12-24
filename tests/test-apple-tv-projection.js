/**
 * tests/test-apple-tv-projection.js - guard for the big-screen lyrics look (#2337, plan L1, D-043)
 *
 * ELI5
 * ----
 * The words on the TV (and a phone's outside screen) must follow a few rules that are easy to break by
 * accident: every animation must respect the "Reduce Motion" switch, no screen file may type its own
 * colours (they all come from the colour file, where a test checks they are easy to read), and the
 * side margin must be the agreed 80 points. This test reads the Swift source (Swift cannot be compiled
 * in this sandbox) and checks all three.
 *
 * Detailed (rules #34 / #35)
 * --------------------------
 * - The files are derived from the tree: every `Projection*.swift` plus `PhonePresentAccessory.swift`
 *   (never a typed list); the colour file is `IHProjectionPalette.swift`.
 * - Comments are stripped first so a comment mentioning `.white` cannot fail the guard.
 * - Reduce Motion: each file that calls `withAnimation(`, `.animation(` or `.transition(` must read
 *   `accessibilityReduceMotion`, and every such call's own text must mention `reduceMotion`.
 * - Colours: no `Color.white`, `.foregroundStyle(.white)`, `Color(red:` and so on in projection files.
 * - Margin: `ProjectionStyle.swift` declares `sideMargin: CGFloat = 80`, and no projection file pads
 *   with a literal number where the style's margin belongs.
 * - Mutation proof: each rule is broken in memory and must go red (run on every execution).
 *
 *   node tests/test-apple-tv-projection.js
 */
import { appSwiftFiles, callArguments, read, stripSwift } from './lib/swift-source.js';

const isProjection = (f) => /\/(Projection[A-Za-z+]*|PhonePresentAccessory)\.swift$/.test(f);
const isPalette = (f) => /\/IHProjectionPalette\.swift$/.test(f);
const ANIMATIONS = ['withAnimation', '.animation', '.transition'];
const COLOUR_NAMES = '(?:white|black|gray|grey|red|green|blue|yellow|orange|purple|pink|cyan|mint|teal|indigo|brown|clear)';

export function check(files) {
    const problems = [];
    const names = Object.keys(files).filter(isProjection);
    if (names.length < 4) problems.push(`only ${names.length} projection files found; the walk is broken`);
    for (const f of names) {
        const code = stripSwift(files[f], { blankStrings: true });
        // Reduce Motion
        const calls = ANIMATIONS.flatMap((n) => callArguments(code, n).map((c) => ({ n, ...c })));
        if (calls.length && !/accessibilityReduceMotion/.test(code)) problems.push(`${f}: animates but never reads accessibilityReduceMotion`);
        for (const c of calls) {
            if (!/reduceMotion/.test(c.args)) problems.push(`${f}: ${c.n}(...) at offset ${c.index} does not depend on reduceMotion`);
        }
        // Fixed colours
        const bad = new RegExp(
            `\\bColor\\.${COLOUR_NAMES}\\b|\\bColor\\(\\s*red:|\\bColor\\(\\s*white:|\\bUIColor\\b|\\bNSColor\\b|` +
            `\\b(?:foregroundStyle|foregroundColor|background|tint|fill|stroke)\\(\\s*\\.${COLOUR_NAMES}\\b|` +
            `\\bColor\\(\\s*"`, 'g');
        for (const m of code.matchAll(bad)) problems.push(`${f}: a colour is typed in the screen file (${m[0].trim()}); take it from IHProjectionPalette / IHColorTokens`);
        // Margins
        if (/\.padding\(\s*(?:\.horizontal\s*,\s*)?\d+\s*\)/.test(code) && /ProjectionCanvasView/.test(f)) {
            problems.push(`${f}: pads the canvas with a literal number; use style.sideMargin / style.verticalMargin`);
        }
    }
    const style = Object.keys(files).find((f) => /\/ProjectionStyle\.swift$/.test(f));
    if (!style) problems.push('ProjectionStyle.swift is missing');
    else if (!/sideMargin:\s*CGFloat\s*=\s*80\b/.test(stripSwift(files[style]))) problems.push('ProjectionStyle.sideMargin default is not 80');
    const canvas = names.find((f) => /ProjectionCanvasView\.swift$/.test(f));
    if (canvas && !/style\.sideMargin/.test(stripSwift(files[canvas]))) problems.push('the canvas does not use style.sideMargin');
    const palette = Object.keys(files).find(isPalette);
    if (!palette) problems.push('IHProjectionPalette.swift (the colour file) is missing');
    else if (!/Color\(red:/.test(files[palette])) problems.push('the colour file holds no colours; they have moved somewhere unchecked');
    return problems;
}

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));

if (process.argv[1] && process.argv[1].endsWith('test-apple-tv-projection.js')) {
    const real = load();
    let failures = 0;
    const say = (ok, m) => { if (!ok) failures++; console.log((ok ? '  ok  ' : '  FAIL ') + m); };
    const found = check(real);
    say(found.length === 0, 'projection files obey Reduce Motion, take colours from the colour file and use the 80-point margin');
    found.forEach((p) => say(false, p));

    const canvas = Object.keys(real).find((f) => /ProjectionCanvasView\.swift$/.test(f));
    const style = Object.keys(real).find((f) => /ProjectionStyle\.swift$/.test(f));
    const mut = (f, fn) => ({ ...real, [f]: fn(real[f]) });
    const mutations = [
        ['animation ignoring Reduce Motion', mut(canvas, (s) => s + '\nfunc f() { withAnimation(.easeIn) { } }\n'), /does not depend on reduceMotion/],
        ['a typed white', mut(canvas, (s) => s + '\nlet c = Color.white\n'), /colour is typed/],
        ['a typed foregroundStyle(.black)', mut(canvas, (s) => s + '\nlet v = Text("a").foregroundStyle(.black)\n'), /colour is typed/],
        ['margin changed to 60', mut(style, (s) => s.replace('sideMargin: CGFloat = 80', 'sideMargin: CGFloat = 60')), /not 80/],
        ['literal padding', mut(canvas, (s) => s.replace('.padding(.horizontal, style.sideMargin)', '.padding(.horizontal, 60)')), /literal number|style\.sideMargin/],
        ['reduce-motion flag never read', mut(canvas, (s) => s.replace('@Environment(\\.accessibilityReduceMotion)', '// removed')), /never reads accessibilityReduceMotion|does not depend/],
    ];
    for (const [name, files, expect] of mutations) say(check(files).some((p) => expect.test(p)), `mutation caught: ${name}`);
    // narrowness: a comment mentioning the forbidden things must not fail
    say(check(mut(canvas, (s) => s + '\n// Color.white withAnimation(.easeIn)\n')).length === 0, 'a comment mentioning them is ignored');
    console.log(failures ? `\n${failures} failed` : '\nall passed');
    process.exit(failures ? 1 : 0);
}
