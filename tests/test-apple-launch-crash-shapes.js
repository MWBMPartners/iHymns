/**
 * tests/test-apple-launch-crash-shapes.js - two Swift shapes that compile fine and then stop the Apple app at launch
 * (#2281 iPhone, #2282 Apple Watch)
 *
 * ELI5
 * ----
 * Both crashes happened at launch, on a real run only, and the compiler said nothing.
 *   1. (#2281) A view reads a shared object from SwiftUI's "environment", but the object was handed down BEFORE
 *      the bar/overlay that reads it was attached, and a bar attached with `.safeAreaInset` does not receive it.
 *      Fix is the order: attach the bar first, hand the object down after.
 *   2. (#2282) A callback written inside a main-thread class belongs to the main thread automatically. The phone
 *      link (WatchConnectivity) calls its "send failed" callback on its own queue, Swift checks "am I on the main
 *      thread?", the answer is no, and the app stops. Fix: build such callbacks in a `nonisolated` function.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Swift files come from the tree (tests/lib/swift-source.js), comments and string contents removed.
 *   A. For every object-style `.environment(x)` (not a `\.keyPath` form), walk forward along the same modifier
 *      chain (brace depth 0, until the chain's enclosing body closes); it is a failure if a
 *      content-building modifier (`safeAreaInset`, `overlay`, `toolbar`, `background`, `inspector`, `ornament`)
 *      comes AFTER it.
 *   B. Every call to `sendMessage(` that passes a `replyHandler: {` or `errorHandler: {` closure must sit inside a
 *      function declared `nonisolated`.
 *   C. Self-tests: a bad A and a bad B snippet are each reported, and the good forms are not.
 *
 * Mutations tried (red, then restored): moving `.environment(nowPlayingViewModel)` above `.safeAreaInset` in
 * RootContainerView; removing `nonisolated` from `sendOverWatchConnectivity`; inlining the sendMessage call
 * back into `send(_:)`.
 *
 * Usage: node tests/test-apple-launch-crash-shapes.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

const CONTENT_MODIFIERS = ['safeAreaInset', 'overlay', 'toolbar', 'background', 'inspector', 'ornament'];

/** Shape A: returns a list of problems for one stripped source. */
export function environmentBeforeContentModifier(code) {
    const problems = [];
    const provider = /\.environment\(\s*(?!\\)/g;
    let m;
    while ((m = provider.exec(code))) {
        // find the end of the .environment( ... ) call
        let i = m.index + m[0].length, depth = 1;
        while (i < code.length && depth > 0) {
            if (code[i] === '(') depth++;
            else if (code[i] === ')') depth--;
            i++;
        }
        // walk the rest of this modifier chain
        let braces = 0;
        for (let j = i; j < code.length; j++) {
            const c = code[j];
            if (c === '{') braces++;
            else if (c === '}') { braces--; if (braces < 0) break; }
            else if (braces === 0 && c === '.') {
                const name = /^\.([A-Za-z]+)/.exec(code.slice(j))?.[1];
                if (name && CONTENT_MODIFIERS.includes(name) && code[j + 1 + name.length] === '(') {
                    const line = code.slice(0, m.index).split('\n').length;
                    problems.push(`.environment(...) at line ${line} comes before .${name}(...); the content of .${name} does not inherit it`);
                    break;
                }
            }
        }
    }
    return problems;
}

/** Shape B: sendMessage with closure handlers outside a `nonisolated` function. */
export function sendMessageOutsideNonisolated(code) {
    const problems = [];
    const call = /\bsendMessage\(/g;
    let m;
    while ((m = call.exec(code))) {
        const before = code.slice(0, m.index);
        if (/func\s+$/.test(before)) continue; // a declaration
        let i = m.index + m[0].length, depth = 1;
        while (i < code.length && depth > 0) {
            if (code[i] === '(') depth++;
            else if (code[i] === ')') depth--;
            i++;
        }
        const args = code.slice(m.index, i);
        if (!/(replyHandler|errorHandler)\s*:\s*\{/.test(args)) continue;
        const funcs = [...before.matchAll(/([^\n{};]*)\bfunc\s+[A-Za-z_]\w*/g)];
        const header = funcs.length ? funcs[funcs.length - 1][1] : '';
        if (!/\bnonisolated\b/.test(header)) {
            const line = before.split('\n').length;
            problems.push(`sendMessage at line ${line} has closure handlers but its function is not nonisolated`);
        }
    }
    return problems;
}

let failures = 0;
const check = (ok, msg) => { if (!ok) { failures++; console.error('FAIL: ' + msg); } };

// C. self-tests
const badA = 'var body: some View { root.environment(vm).safeAreaInset(edge: .bottom) { Bar() } }';
const goodA = 'var body: some View { root.safeAreaInset(edge: .bottom) { Bar() }.environment(vm).sheet(item: $x) { S() } }';
const keyPathA = 'root.environment(\\.locale, x).overlay { Y() }';
check(environmentBeforeContentModifier(badA).length === 1, 'self-test: environment before safeAreaInset not reported');
check(environmentBeforeContentModifier(goodA).length === 0, 'self-test: correct order reported');
check(environmentBeforeContentModifier(keyPathA).length === 0, 'self-test: key-path form reported');
const badB = '@MainActor final class C { func send() { WCSession.default.sendMessage(m, replyHandler: { r in }, errorHandler: { e in }) } }';
const goodB = '@MainActor final class C { nonisolated static func go() { WCSession.default.sendMessage(m, replyHandler: { r in }, errorHandler: { e in }) } }';
const nilB = 'final class D { func s() { session.sendMessage(m, replyHandler: nil, errorHandler: nil) } }';
check(sendMessageOutsideNonisolated(badB).length === 1, 'self-test: isolated sendMessage not reported');
check(sendMessageOutsideNonisolated(goodB).length === 0, 'self-test: nonisolated sendMessage reported');
check(sendMessageOutsideNonisolated(nilB).length === 0, 'self-test: nil handlers reported');

// A + B over the real tree
const files = appSwiftFiles();
check(files.length > 50, `found only ${files.length} Swift files; the tree walk is broken`);
let sawSend = false;
for (const f of files) {
    const code = stripSwift(read(f), { blankStrings: true });
    for (const p of environmentBeforeContentModifier(code)) check(false, `${f}: ${p}`);
    for (const p of sendMessageOutsideNonisolated(code)) check(false, `${f}: ${p}`);
    if (/\bsendMessage\(/.test(code) && /errorHandler\s*:\s*\{/.test(code)) sawSend = true;
}
check(sawSend, 'no sendMessage with closure handlers found anywhere; the check is looking at nothing');

if (failures) { console.error(`${failures} failure(s)`); process.exit(1); }
console.log('test-apple-launch-crash-shapes: ok');
