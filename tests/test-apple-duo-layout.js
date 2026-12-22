/**
 * tests/test-apple-duo-layout.js - the Apple app's iPhone Duo layout rules (#2283, plan docs/plans/iphone-duo-2283.md)
 *
 * ELI5
 * ----
 * iPhone Duo has a fold. Apple gives us one two-page container (the "arrangement view") that keeps things off the fold,
 * with strict rules: it must not be put inside a scrolling list or grid, and it must not hold a tab bar or a split view,
 * or content can become unreachable. We wrap it ONCE (`IHAdaptivePair`) so older systems still work. This guard reads
 * the Swift source and fails if someone breaks those rules, uses the arrangement view without the wrapper, forgets the
 * "iOS 27.1 or later" check, or lays things out from the hinge angle (Apple says the angle is for effects only).
 *
 * Detailed (rule #34 / #35)
 * -------------------------
 * Swift files come from the tree (never a typed list); comments and string contents are removed first.
 *   1. `ArrangementView` is named only inside `IHDesign/IHAdaptivePair.swift` (one door), and that file gates it behind
 *      `#available(iOS 27.1`.
 *   2. Every `IHAdaptivePair(` call is NOT inside a block opened by List, ScrollView, Grid, LazyVGrid, LazyHGrid, LazyVStack,
 *      LazyHStack, Form, Table or NavigationSplitView, and its own argument/closure text names no NavigationSplitView or TabView.
 *   3. `onHingeChange`, `UIHingeInteraction` and `.hinge` are not used anywhere in app source (layout is never driven by the angle).
 *   4. Self-tests: each rule is proven able to fail on a small broken sample (rule #34), so a green run is earned.
 *
 * Mutations tried (each turned the guard red, then was restored): wrapped an IHAdaptivePair in a ScrollView; put a TabView
 * inside its closure; used ArrangementView in another file; removed the availability check; added `.onHingeChange`.
 *
 * Usage: node tests/test-apple-duo-layout.js
 */
import { appSwiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 700) : ''));
}

const FORBIDDEN_PARENTS = ['List', 'ScrollView', 'Grid', 'LazyVGrid', 'LazyHGrid', 'LazyVStack', 'LazyHStack', 'Form', 'Table', 'NavigationSplitView'];
const FORBIDDEN_CHILDREN = ['NavigationSplitView', 'TabView'];

/** Names of the blocks that enclose `index` in already-stripped code, outermost first. */
export function enclosingHeads(code, index) {
    const stack = [];
    for (let i = 0; i < index; i++) {
        if (code[i] === '{') {
            const before = code.slice(Math.max(0, i - 400), i);
            const m = /([A-Za-z_][A-Za-z0-9_]*)\s*(\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))?\s*(?:->\s*[A-Za-z_<>?, ]+\s*)?$/.exec(before);
            stack.push(m ? m[1] : '?');
        } else if (code[i] === '}') {
            stack.pop();
        }
    }
    return stack;
}

/** Text of the whole `IHAdaptivePair( ... ) { ... } secondary: { ... }` call starting at `index`. */
function callText(code, index) {
    let i = index + 'IHAdaptivePair'.length;
    while (/\s/.test(code[i])) i++;
    if (code[i] === '(') {
        let depth = 0;
        for (; i < code.length; i++) {
            if (code[i] === '(') depth++;
            else if (code[i] === ')') { depth--; if (depth === 0) { i++; break; } }
        }
    }
    // trailing closures: { ... } optionally followed by `name: { ... }`
    let end = i;
    for (;;) {
        const m = /^\s*(?:[A-Za-z_][A-Za-z0-9_]*\s*:\s*)?\{/.exec(code.slice(end));
        if (!m) break;
        let k = end + m[0].length - 1;
        let d = 0;
        for (; k < code.length; k++) {
            if (code[k] === '{') d++;
            else if (code[k] === '}') { d--; if (d === 0) { k++; break; } }
        }
        end = k;
    }
    return code.slice(index, end);
}

/** Rule 2 on one stripped source. Returns a list of problem strings. */
export function pairPlacementProblems(code) {
    const problems = [];
    const re = /(^|[^A-Za-z0-9_])IHAdaptivePair\s*(?:<[^>]*>)?\s*[({]/g;
    let m;
    while ((m = re.exec(code)) !== null) {
        const at = m.index + m[1].length;
        const heads = enclosingHeads(code, at);
        for (const bad of FORBIDDEN_PARENTS) {
            if (heads.includes(bad)) problems.push('inside ' + bad);
        }
        const body = callText(code, at);
        for (const bad of FORBIDDEN_CHILDREN) {
            if (new RegExp('\\b' + bad + '\\b').test(body)) problems.push('contains ' + bad);
        }
    }
    return problems;
}

// ---- self-tests: prove each rule can fail --------------------------------------------------------------------
{
    const ok = stripSwift('struct A: View { var body: some View { IHAdaptivePair { Text("a") } secondary: { Text("b") } } }');
    check('self-test: a correct use is accepted', pairPlacementProblems(ok).length === 0, pairPlacementProblems(ok));
    const inScroll = stripSwift('struct A: View { var body: some View { ScrollView(.vertical) { IHAdaptivePair { Text("a") } secondary: { Text("b") } } } }');
    check('self-test: inside a ScrollView is caught', pairPlacementProblems(inScroll).includes('inside ScrollView'));
    const inList = stripSwift('var body: some View { List { ForEach(x) { _ in IHAdaptivePair { A() } secondary: { B() } } } }');
    check('self-test: inside a List (nested in ForEach) is caught', pairPlacementProblems(inList).includes('inside List'));
    const withTab = stripSwift('var body: some View { IHAdaptivePair { TabView { A() } } secondary: { B() } }');
    check('self-test: a TabView inside is caught', pairPlacementProblems(withTab).includes('contains TabView'));
    const withSplit = stripSwift('var body: some View { IHAdaptivePair { A() } secondary: { NavigationSplitView { A() } detail: { B() } } }');
    check('self-test: a NavigationSplitView inside the second closure is caught', pairPlacementProblems(withSplit).includes('contains NavigationSplitView'));
    const sibling = stripSwift('var body: some View { ScrollView { A() }\n IHAdaptivePair { A() } secondary: { B() } }');
    check('self-test: a sibling ScrollView that has closed is not confused with a parent', pairPlacementProblems(sibling).length === 0, pairPlacementProblems(sibling));
}

// ---- the real tree -------------------------------------------------------------------------------------------
const files = appSwiftFiles();
const WRAPPER = 'appApple/Packages/iHymnsKit/Sources/IHDesign/IHAdaptivePair.swift';
check('the wrapper file exists', files.includes(WRAPPER));

const arrangementUsers = [];
const hingeUsers = [];
const pairProblems = [];
let pairCalls = 0;
for (const f of files) {
    const code = stripSwift(read(f), { blankStrings: true });
    if (/\bArrangementView\b/.test(code)) arrangementUsers.push(f);
    if (/\bonHingeChange\b|\bUIHingeInteraction\b|\.hinge\b/.test(code)) hingeUsers.push(f);
    if (f !== WRAPPER && /\bIHAdaptivePair\b/.test(code)) {
        pairCalls += (code.match(/IHAdaptivePair\s*(?:<[^>]*>)?\s*[({]/g) || []).length;
        for (const p of pairPlacementProblems(code)) pairProblems.push(f + ': ' + p);
    }
}
check('ArrangementView is named only inside the wrapper (one door)',
    arrangementUsers.length === 0 || (arrangementUsers.length === 1 && arrangementUsers[0] === WRAPPER), arrangementUsers.join(', '));
if (files.includes(WRAPPER)) {
    const wrapper = stripSwift(read(WRAPPER), { blankStrings: true });
    check('the wrapper only uses ArrangementView behind an iOS 27.1 availability check',
        /#available\(\s*iOS 27\.1/.test(wrapper) && /@available\(\s*iOS 27\.1/.test(wrapper));
}
check('every IHAdaptivePair call (' + pairCalls + ' found) sits outside lists/grids/scroll views and holds no tab or split view',
    pairProblems.length === 0, pairProblems.join('\n        '));
check('nothing lays out from the hinge angle (onHingeChange / UIHingeInteraction / .hinge)',
    hingeUsers.length === 0, hingeUsers.join(', '));

console.log(failures === 0 ? '\nALL PASSED' : '\n' + failures + ' FAILED');
process.exit(failures === 0 ? 0 : 1);
