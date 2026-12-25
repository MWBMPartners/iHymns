/**
 * tests/test-apple-icon-button-labels.js - every icon-only control in the Apple app has a spoken label
 * (accounts programme #2300, phase A1; native-feel standard docs/standards/native-feel-apple.md)
 *
 * ELI5
 * ----
 * A button that shows only a picture (a heart, a cross, a chevron) is silent to a blind person: VoiceOver reads
 * "button" and nothing else. Every such control needs a short spoken name (`.accessibilityLabel("Close")`).
 * This check reads all the Swift source, finds every control whose face is only an image, and fails the build
 * for any that has no spoken name.
 *
 * Detailed (rules #34, #35)
 * -------------------------
 * - Files come from the tree (`appSwiftFiles()`), comments are removed and string contents blanked, so a
 *   comment that mentions `.accessibilityLabel(` can never satisfy the check. Nothing is a typed list of
 *   screens: a new screen is covered the day it exists.
 * - A "control" is `Button`, `Menu`, `NavigationLink`, `Link` or `ShareLink`, written as `Name { action } label: { face }`,
 *   `Name(action: x) { face }`, `Name(destination: x) { face }` or `Name(value: x) { face }`. A control with a
 *   title argument (`Button("Save") { ... }`) has words already and is skipped. A control whose face has a `Text(`
 *   or a `Label(` has words and is skipped. A face with an `Image(` and no words is ICON-ONLY.
 * - An icon-only control passes when `.accessibilityLabel(` appears inside its face or in the chain of modifiers
 *   written straight after it. `.accessibilityHidden(true)` does NOT pass: a hidden button cannot be used.
 * - An `Image(...)` with `.onTapGesture` and no spoken label is the same fault and is also reported.
 * - Floor: the scan must find at least FLOOR icon-only controls, so a scanner that stops matching reports a
 *   failure instead of a confident green (rule #34). Self-tests prove the judge can fail.
 *
 * Mutation proof (each turned the guard red, then was restored): removing a `.accessibilityLabel` from a real
 * icon-only button; changing `Button` to a name the scanner does not know is NOT a mutation of the source and is
 * covered by the floor; the self-tests below fail if the judge stops reporting an unlabelled icon button.
 *
 * Reading order inside a screen is a separate job (#2329) and is not checked here.
 *
 * Usage: node tests/test-apple-icon-button-labels.js
 */
import { appSwiftFiles, read, stripSwift, braceBlock, selfTest } from './lib/swift-source.js';

selfTest();

/** The scanner must find at least this many icon-only controls in the real tree, or it is not looking properly. */
const FLOOR = 10;

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 1500) : ''));
}

const CONTROLS = ['Button', 'Menu', 'NavigationLink', 'Link', 'ShareLink'];
const SKIP_SPACE = (s, i) => { while (i < s.length && /\s/.test(s[i])) i++; return i; };

/** Index just after the balanced `(...)` that opens at `i`, or -1. */
function afterParens(s, i) {
    let depth = 0;
    for (let k = i; k < s.length; k++) {
        if (s[k] === '(') depth++;
        else if (s[k] === ')') { depth--; if (depth === 0) return k + 1; }
    }
    return -1;
}

/** The text of the modifier chain written straight after index `i` (`.a(...) .b { ... } ...`). */
function modifierChain(s, i) {
    let k = i;
    let end = i;
    for (;;) {
        k = SKIP_SPACE(s, k);
        if (s[k] !== '.') break;
        const m = /^\.[A-Za-z_][A-Za-z0-9_]*/.exec(s.slice(k));
        if (!m) break;
        k += m[0].length;
        if (s[k] === '(') { const e = afterParens(s, k); if (e < 0) break; k = e; }
        const j = SKIP_SPACE(s, k);
        if (s[j] === '{') { const b = braceBlock(s, j); if (!b) break; k = b.end + 1; }
        end = k;
    }
    return s.slice(i, end);
}

/** Containers and shapes that carry no words of their own. Any OTHER named view in a face might (SongSummaryRow does). */
const WORDLESS = new Set(['Image', 'HStack', 'VStack', 'ZStack', 'Group', 'Spacer', 'Circle', 'Capsule', 'Rectangle', 'RoundedRectangle', 'Divider']);
/** `s` with everything inside round brackets removed, so only the views written at the top of a face remain. */
function blankParens(s) {
    let out = ''; let depth = 0;
    for (const ch of s) {
        if (ch === '(') { if (depth === 0) out += '('; depth++; } else if (ch === ')') { depth--; if (depth === 0) out += ')'; } else if (depth === 0) out += ch;
    }
    return out;
}
const hasWords = (face) => {
    if (/\bText\s*\(/.test(face) || /\bLabel\s*\(/.test(face)) return true;
    // Another view that is not a plain container may show words (a song row, a badge): not icon-only.
    for (const n of blankParens(face).matchAll(/(^|[^.\w])([A-Z][A-Za-z0-9]*)\s*\(\)/g)) if (!WORDLESS.has(n[2])) return true;
    return false;
};
const hasImage = (face) => /\bImage\s*\(/.test(face);
const spoken = (text) => /\.accessibilityLabel\s*\(/.test(text);

/**
 * Judge one stripped source string. PURE. Returns {iconOnly, problems:[{what, line, snippet}]}.
 */
export function judge(code, file = '') {
    const problems = [];
    let iconOnly = 0;
    const lineOf = (idx) => code.slice(0, idx).split('\n').length;
    const report = (idx, what) => problems.push({ what, line: lineOf(idx), snippet: code.slice(idx, idx + 90).replace(/\s+/g, ' '), file });

    const re = new RegExp('(^|[^A-Za-z0-9_.])(' + CONTROLS.join('|') + ')(?=\\s*[({])', 'g');
    let m;
    while ((m = re.exec(code)) !== null) {
        const at = m.index + m[1].length;
        let k = at + m[2].length;
        k = SKIP_SPACE(code, k);
        let args = '';
        if (code[k] === '(') {
            const e = afterParens(code, k);
            if (e < 0) continue;
            args = code.slice(k + 1, e - 1);
            k = e;
        }
        // A title argument means the control has words already.
        if (/^\s*(""|String\s*\(|LocalizedStringKey\s*\()/.test(args)) continue;
        k = SKIP_SPACE(code, k);
        let first = null;
        let second = null;
        let endIdx = k;
        if (code[k] === '{') {
            first = braceBlock(code, k);
            if (!first) continue;
            endIdx = first.end + 1;
            const j = SKIP_SPACE(code, endIdx);
            if (code.slice(j, j + 6) === 'label:') {
                const o = SKIP_SPACE(code, j + 6);
                if (code[o] === '{') { second = braceBlock(code, o); if (second) endIdx = second.end + 1; }
            }
        }
        let face = null;
        if (second) face = second.text;
        else if (first && /\b(action|destination|value)\s*:/.test(args)) face = first.text;
        else if (!first && /\blabel\s*:\s*\{/.test(args)) face = args.slice(args.indexOf('label:'));
        if (face === null) continue;
        if (hasWords(face) || !hasImage(face)) continue;
        iconOnly++;
        const chain = modifierChain(code, endIdx);
        if (!spoken(face) && !spoken(chain)) report(at, m[2] + ' shows only a picture and has no .accessibilityLabel');
    }

    // An image that reacts to taps is a button with no name.
    const imgRe = /(^|[^A-Za-z0-9_.])Image\s*\(/g;
    while ((m = imgRe.exec(code)) !== null) {
        const at = m.index + m[1].length;
        const open = code.indexOf('(', at);
        const e = afterParens(code, open);
        if (e < 0) continue;
        const chain = modifierChain(code, e);
        if (/\.onTapGesture\b/.test(chain)) {
            iconOnly++;
            if (!spoken(chain)) report(at, 'an Image that takes taps has no .accessibilityLabel');
        }
    }
    return { iconOnly, problems };
}

// ---- self-tests: prove the judge can fail (rule #34) ------------------------------------------------------
const bad = (src) => judge(stripSwift(src, { blankStrings: true })).problems.length;
const good = (src) => judge(stripSwift(src, { blankStrings: true })).problems.length === 0;
const selfFailures = [];
const expect = (name, cond) => { if (!cond) selfFailures.push(name); };
expect('an unlabelled icon button is reported', bad('Button { go() } label: { Image(systemName: "heart") }') === 1);
expect('a label inside the face passes', good('Button { go() } label: { Image(systemName: "heart").accessibilityLabel("Save") }'));
expect('a label after the button passes', good('Button { go() } label: { Image(systemName: "heart") }\n    .accessibilityLabel("Save")'));
expect('a label after a chain of other modifiers passes', good('Button(action: go) { Image(systemName: "x") }\n    .buttonStyle(.plain)\n    .frame(width: 44)\n    .accessibilityLabel("Close")'));
expect('a label in a comment does not count', bad('Button { go() } label: { Image(systemName: "heart") } // .accessibilityLabel("Save")') === 1);
expect('a hidden icon button is still reported', bad('Button { go() } label: { Image(systemName: "heart") }\n .accessibilityHidden(true)') === 1);
expect('a button with a title is fine', good('Button("Save") { go() }'));
expect('a button with words in its face is fine', good('Button { go() } label: { Label("Save", systemImage: "heart") }'));
expect('a face holding another view (a song row) is not treated as icon-only', good('Button { a() } label: { HStack { SongSummaryRow(s); Image(systemName: "checkmark") } }'));
expect('an image and a text is fine', good('Button { go() } label: { HStack { Image(systemName: "x"); Text("Close") } }'));
expect('a menu with only an icon is reported', bad('Menu { Button("A") { a() } } label: { Image(systemName: "ellipsis") }') === 1);
expect('a link with only an icon is reported', bad('NavigationLink(destination: X()) { Image(systemName: "gear") }') === 1);
expect('a tappable image with no label is reported', bad('Image(systemName: "xmark").onTapGesture { close() }') === 1);
expect('a tappable image with a label passes', good('Image(systemName: "xmark").onTapGesture { close() }.accessibilityLabel("Close")'));
expect('a decorative image outside any control is ignored', good('HStack { Image(systemName: "star") ; Text("x") }'));
expect('a label on the NEXT control does not rescue this one',
    bad('Button { a() } label: { Image(systemName: "a") }\nButton { b() } label: { Image(systemName: "b") }\n .accessibilityLabel("B")') === 1);
check('self-tests: the judge reports what it should and passes what it should', selfFailures.length === 0, selfFailures.join('; '));

// ---- the real tree ----------------------------------------------------------------------------------------
const files = appSwiftFiles();
let totalIconOnly = 0;
const allProblems = [];
for (const f of files) {
    const code = stripSwift(read(f), { blankStrings: true });
    const r = judge(code, f);
    totalIconOnly += r.iconOnly;
    allProblems.push(...r.problems);
}
check('scanned the Apple app source', files.length > 100, files.length + ' files');
check('the scanner finds icon-only controls (floor ' + FLOOR + ', found ' + totalIconOnly + ')', totalIconOnly >= FLOOR);
check('every icon-only control has a spoken label' + (allProblems.length ? ' (' + allProblems.length + ' without)' : ''),
    allProblems.length === 0,
    allProblems.map((p) => p.file + ':' + p.line + '  ' + p.what + '  ' + p.snippet).join('\n        '));

console.log(failures === 0 ? '\nAll checks passed.' : '\n' + failures + ' check(s) failed.');
process.exit(failures === 0 ? 0 : 1);
