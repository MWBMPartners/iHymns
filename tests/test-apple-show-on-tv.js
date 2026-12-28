/**
 * tests/test-apple-show-on-tv.js - the rules "Show on TV from anywhere on the phone" must never break
 * (R1, issue #2345, plan docs/plans/apple-tv-programme.md section R1; rules #35, #56, #60)
 *
 * ELI5
 * ----
 * The phone keeps ONE link to the TV. If a screen could end it, leaving that screen would drop the TV in the
 * middle of a hymn; if two places built a link, they would fight; if "Show on TV" sent before reading, or sent
 * twice after a lost reply, the wrong song could land on the screen. Eight things must stay true:
 *   1. Exactly one non-test file builds a `RemoteControlCoordinator` (the link): RemoteLinkController.
 *   2. No view ends the link when it disappears: no `.stop()` on the coordinator anywhere outside the
 *      coordinator itself, and no `onDisappear` body that stops or disconnects.
 *   3. The controller starts no networking when it is built or prepared: its init, `shared` and `prepare()`
 *      never call `start`, discovery or connect.
 *   4. ShowOnTVFlow reads the TV (`waitForControlling`) BEFORE its one `send`, and has exactly one `send`.
 *   5. ShowOnTVFlow touches no network type (it works through the link protocol only).
 *   6. The bar and the questions are wired at the root: TVNowShowingBar in AdaptiveTabShell and RootContainerView,
 *      `.remoteLinkPrompts()` and the first-screen `prepare()` task in RootContainerView.
 *   7. "Show on TV" is offered on the song page (toolbar) and in every song row's menu (SongSummaryRow).
 *   8. Siri's intent uses the real link (no placeholder `{ nil }`), and nothing here hands SwiftUI an
 *      object-style `.environment(` (the launch-crash class, #2281).
 *
 * Detailed (rules #34, #35)
 * -------------------------
 * Files come from the tree; comments are stripped first. Each check is a pure function over a {path: code}
 * map; the self-test at the end breaks each rule in a copy and requires its check to go red.
 *
 * Usage: node tests/test-apple-show-on-tv.js
 */
import { appSwiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();

const base = (p) => p.split('/').pop();
const find = (files, name) => Object.keys(files).find((f) => base(f) === name + '.swift');
const isTest = (f) => /(^|\/)(Tests|UITests)\//.test(f);

export function checkAll(files) {
    const out = {};
    const get = (n) => { const f = find(files, n); return f ? files[f] : null; };
    const controller = get('RemoteLinkController');
    const flow = get('ShowOnTVFlow');

    // 1
    const builders = Object.keys(files).filter((f) => !isTest(f) && /\bRemoteControlCoordinator\(/.test(files[f]) && base(f) !== 'RemoteControlCoordinator.swift');
    out['one place builds the coordinator'] = builders.length === 1 && base(builders[0]) === 'RemoteLinkController.swift'
        ? [] : ['the coordinator is built in: ' + (builders.map(base).join(', ') || 'nowhere')];

    // 2
    const p2 = [];
    for (const f of Object.keys(files)) {
        if (isTest(f) || /RemoteControlCoordinator/.test(base(f))) continue;
        const code = files[f];
        if (/await\s+(RemoteLinkController\.shared\.)?coordinator\.stop\(\)/.test(code)) p2.push(base(f) + ' stops the coordinator');
        for (const m of code.matchAll(/\.onDisappear\s*\{/g)) {
            let depth = 1, i = m.index + m[0].length, start = i;
            while (i < code.length && depth > 0) { if (code[i] === '{') depth++; else if (code[i] === '}') depth--; i++; }
            if (/\b(stop|disconnect|endControl)\s*\(/.test(code.slice(start, i)) && /oordinator|RemoteLink|session/.test(code.slice(start, i))) p2.push(base(f) + ': onDisappear ends the link');
        }
    }
    out['no view ends the link'] = p2;

    // 3
    const p3 = [];
    if (!controller) p3.push('RemoteLinkController.swift is missing');
    else {
        const NET = /\.(start|startLink|beginDiscovery|startDiscovery|attach|connectToSaved|connect)\s*\(/;
        for (const m of controller.matchAll(/\binit\(/g)) {
            let i = m.index + m[0].length, depth = 1;
            while (i < controller.length && depth > 0) { if (controller[i] === '(') depth++; else if (controller[i] === ')') depth--; i++; }
            const open = controller.indexOf('{', i);
            let d = 1, j = open + 1;
            while (j < controller.length && d > 0) { if (controller[j] === '{') d++; else if (controller[j] === '}') d--; j++; }
            if (NET.test(controller.slice(open, j))) p3.push('an init starts networking');
        }
        const prep = controller.match(/func prepare\(\)[\s\S]*?\n    \}/);
        if (!prep) p3.push('prepare() not found');
        else if (/\.(start|startLink|beginDiscovery|startDiscovery|attach|connectToSaved)\s*\(/.test(prep[0])) p3.push('prepare() starts networking');
        if (!/static let shared = RemoteLinkController\(\)/.test(controller)) p3.push('shared instance missing');
        if (!/private var coordinatorStorage/.test(controller.replace(/@ObservationIgnored\s+/g, ''))) p3.push('the coordinator is not built lazily');
    }
    out['building the controller starts no networking'] = p3;

    // 4
    const p4 = [];
    if (!flow) p4.push('ShowOnTVFlow.swift is missing');
    else {
        const run = flow.match(/static func run\([\s\S]*$/)?.[0] ?? '';
        const sends = [...run.matchAll(/link\.send\(/g)];
        if (sends.length !== 1) p4.push('ShowOnTVFlow.run has ' + sends.length + ' sends, not 1');
        const firstRead = run.search(/waitForControlling\(/);
        if (firstRead < 0 || (sends[0] && firstRead > sends[0].index)) p4.push('ShowOnTVFlow.run does not read the TV before it sends');
        if (!/needsReplaceConfirmation/.test(run) || !/lastSentByThisPhone/.test(run)) p4.push('the replace question is gone');
    }
    out['read first, send once'] = p4;

    // 5
    out['the flow touches no network type'] = flow && /\b(URLSession|NWConnection|NWBrowser|RemoteSessionActor|RemoteControlSession)\b/.test(flow)
        ? ['ShowOnTVFlow reaches the network itself'] : [];

    // 6
    const p6 = [];
    const root = get('RootContainerView'), shell = get('AdaptiveTabShell');
    if (!shell || !/TVNowShowingBar\(/.test(shell)) p6.push('AdaptiveTabShell has no TVNowShowingBar');
    if (!root || !/TVNowShowingBar\(/.test(root)) p6.push('RootContainerView has no TVNowShowingBar');
    // Review S5: the root AND each sheet that can hold a song (now playing, deep link) can ask; the newest asks.
    if (!root || (root.match(/\.remoteLinkPrompts\(rootViewModel: viewModel\)/g) ?? []).length < 3) p6.push('the Show-on-TV questions are not available at the root and inside both song sheets');
    const showViews = get('ShowOnTVViews');
    if (!showViews || !/link\.prompt != nil && link\.isPromptHost\(hostId, window: window\)/.test(showViews)) p6.push('only the newest screen on show may ask the Show-on-TV question');
    if (!root || !/\.task\s*\{\s*await RemoteLinkController\.shared\.prepare\(\)/.test(root)) p6.push('the saved TVs are not read in the first-screen task');
    if (!root || !/RemoteLinkController\.shared\.setScenePhaseActive/.test(root)) p6.push('the scene phase does not reach the link');
    out['bar, questions and scene wiring'] = p6;

    // 7
    const p7 = [];
    if (!get('SongDetailToolbar') || !/ShowOnTVButton\(/.test(get('SongDetailToolbar'))) p7.push('the song page has no Show on TV button');
    if (!get('SongSummaryRow') || !/showOnTVContextMenu\(/.test(get('SongSummaryRow'))) p7.push('song rows have no Show on TV menu item');
    const views = get('ShowOnTVViews');
    if (!views || /if\s+link\.hasPairedTV\s*\{/.test(views)) p7.push('the button is hidden until a TV is paired (D-075: it is always visible)');
    const ctl = get('RemoteLinkController');
    if (!ctl || !/if !hasPairedTV \{\s*prompt = \.noTV\s*return\s*\}/.test(ctl)) p7.push('with no TV paired the button must explain and offer pairing without starting networking');
    out['Show on TV is offered where people read songs'] = p7;

    // 8
    const p8 = [];
    const intent = get('ShowOnTVIntent');
    if (!intent || /connectedTV:\s*String\?\s*\{\s*nil\s*\}/.test(intent) || !/RemoteLinkController\.shared/.test(intent)) p8.push('Siri still uses the placeholder');
    for (const n of ['TVNowShowingBar', 'ShowOnTVViews', 'RemoteLinkController']) {
        const c = get(n);
        if (c && /\.environment\(\s*(?!\\)/.test(c)) p8.push(n + ' hands SwiftUI an object-style .environment(');
    }
    out['Siri uses the real link; no object environment'] = p8;
    return out;
}

const files = Object.fromEntries(appSwiftFiles().map((f) => [f, stripSwift(read(f))]));
let failures = 0;
console.log('Show on TV from anywhere (R1)');
const real = checkAll(files);
for (const [name, problems] of Object.entries(real)) {
    if (problems.length === 0) console.log('  PASS  ' + name);
    else { failures++; console.log('  FAIL  ' + name + '\n        ' + problems.slice(0, 5).join('\n        ')); }
}

const mutate = (name, fn) => {
    const f = find(files, name);
    if (!f) throw new Error('mutation target file missing: ' + name);
    const copy = { ...files, [f]: fn(files[f]) };
    return checkAll(copy);
};
const cases = [
    ['one place builds the coordinator', () => mutate('RemoteControlView', (s) => s + '\nlet c = RemoteControlCoordinator()\n')],
    ['no view ends the link', () => mutate('RemoteControlView', (s) => s.replace('.task {', '.onDisappear { Task { await coordinator.stop() } }\n            .task {'))],
    ['no view ends the link', () => mutate('TVNowShowingBar', (s) => s + '\nstruct X: View { var body: some View { Text("a").onDisappear { Task { await RemoteLinkController.shared.disconnect() } } } }\n')],
    ['building the controller starts no networking', () => mutate('RemoteLinkController', (s) => s.replace('self.makeCoordinator = makeCoordinator', 'self.makeCoordinator = makeCoordinator\n        Task { await RemoteLinkController.shared.startLink() }'))],
    ['building the controller starts no networking', () => mutate('RemoteLinkController', (s) => s.replace('await coordinator.loadSavedTVs()', 'await coordinator.start()'))],
    ['read first, send once', () => mutate('ShowOnTVFlow', (s) => s.replace('guard let before = await link.waitForControlling', 'await link.send(.ping)\n        guard let before = await link.waitForControlling'))],
    ['read first, send once', () => mutate('ShowOnTVFlow', (s) => s.replace('if let reread = await link.waitForControlling', 'await link.send(.selectSong(songId: songId, componentIndex: nil, lineIndex: nil))\n        if let reread = await link.waitForControlling'))],
    ['the flow touches no network type', () => mutate('ShowOnTVFlow', (s) => s + '\nlet x = URLSession.shared\n')],
    ['bar, questions and scene wiring', () => mutate('RootContainerView', (s) => s.replaceAll('.remoteLinkPrompts(rootViewModel: viewModel)', ''))],
    ['bar, questions and scene wiring', () => mutate('RootContainerView', (s) => s.replace('.remoteLinkPrompts(rootViewModel: viewModel)\n            .mergeAskDialog', '.mergeAskDialog'))],
    ['bar, questions and scene wiring', () => mutate('ShowOnTVViews', (s) => s.replace(' && link.isPromptHost(hostId, window: window)', ''))],
    ['bar, questions and scene wiring', () => mutate('AdaptiveTabShell', (s) => s.replace('TVNowShowingBar(', 'Text('))],
    ['Show on TV is offered where people read songs', () => mutate('SongDetailToolbar', (s) => s.replace('ShowOnTVButton(', 'Text('))],
    ['Show on TV is offered where people read songs', () => mutate('SongSummaryRow', (s) => s.replace('.showOnTVContextMenu(', '.accessibilityHint('))],
    ['Siri uses the real link; no object environment', () => mutate('ShowOnTVIntent', (s) => s.replace('RemoteLinkController.shared.connectedTVName', 'nil').replace(/RemoteLinkController\.shared/g, 'Other'))],
    ['Siri uses the real link; no object environment', () => mutate('TVNowShowingBar', (s) => s + '\nlet v = Text("a").environment(thing)\n')],
];
for (const [name, go] of cases) {
    let result;
    try { result = go(); } catch (e) { failures++; console.log('  FAIL  self-test setup: ' + e.message); continue; }
    if (result[name].length === 0) { failures++; console.log('  FAIL  self-test: breaking "' + name + '" did not turn it red'); }
}
console.log(failures === 0 ? 'ALL PASS (' + cases.length + ' mutations proven)' : failures + ' FAILED');
process.exit(failures === 0 ? 0 : 1);
