/**
 * tests/test-apple-service-controls.js - Siri, Shortcuts, the Action button, Apple Pencil and the hardware
 * keyboard drive a running set-list service through the SAME step as the buttons (#2305 phase A5)
 *
 * ELI5
 * ----
 * While a service is open you can say "Next song", press the Action button, double-tap a Pencil or press the
 * right arrow. All of them must move the one pager the on-screen buttons move, say plainly "no service is open"
 * when there is none, and never say a song title the build may not show (public-domain stores, D-017..D-020).
 *
 * Detailed (rules #34, #35, #51, #56, #57; decisions D-017..D-020, D-037, D-038)
 * ------------------------------------------------------------------------------
 * Swift cannot be compiled by Node, so this reads the source (comments stripped, files found from the tree).
 * Real behaviour is proven by `swift test` (ServiceVoiceControlTests) and by building the iHymns, iHymnsWatch
 * and iHymnsTV schemes. Intents are found by walking the tree for `: AppIntent` structs that use the service
 * hub, not from a typed list. Each check also runs on mutated copies that must turn red. Mutations tried (each
 * red, then restored): a second stepper call outside performServiceStep; an intent that keeps its own place;
 * an intent reading titles or the catalogue; a step intent that opens the app; a missing "no service" sentence;
 * an intent with no shortcut; a shortcut phrase without the app name; a duplicated phrase; more than ten
 * shortcuts; the Pencil acting while no service is open or on squeeze start; a Pencil handler that bypasses
 * go(_:); the arrow keys leaving the bar or losing their tvOS/watchOS guard; the shortcuts list forgetting the
 * service; the voice file reading a title or the pager.
 *
 * Usage: node tests/test-apple-service-controls.js
 */
import { swiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.join('\n        '));
}
const appFiles = swiftFiles().filter((f) => !/(^|\/)(Tests|UITests)\//.test(f));
const find = (suffix) => {
    const hit = appFiles.filter((f) => f.endsWith(suffix));
    if (hit.length !== 1) throw new Error('expected exactly one ' + suffix + ', found ' + hit.length);
    return hit[0];
};

function judgeHub(src) {
    const code = stripSwift(src);
    const p = [];
    const fn = /public func performServiceStep\(_ step: WatchServiceStep\) -> ServiceStepOutcome \{[\s\S]*?\n    \}\n/.exec(code);
    if (!fn) return p.concat('performServiceStep not found (the one step function for the watch and for Siri)');
    if (!/guard let serviceStepper else \{ return \.noService \}/.test(fn[0])) p.push('performServiceStep does not answer .noService when no service is open');
    if (!/case \.moved: return \.moved\(serviceRun\)/.test(fn[0]) || !/case \.atStart: return \.atStart/.test(fn[0]) || !/case \.atEnd: return \.atEnd/.test(fn[0])) p.push('performServiceStep does not map moved / atStart / atEnd');
    const calls = [...code.matchAll(/serviceStepper\??\(/g)].length;
    if (calls !== 1) p.push('the stepper is called from ' + calls + ' places; it must be exactly one (inside performServiceStep)');
    const exec = /private func executeService[\s\S]*?\n    \}\n/.exec(code);
    if (!exec || !/performServiceStep\(step\)/.test(exec[0])) p.push('the watch reply no longer goes through performServiceStep (a second step path)');
    return p;
}

function judgeVoice(src) {
    const code = stripSwift(src);
    const p = [];
    if (/\b(ServicePaging|SongID|SongSummary|catalogue|songSummariesForIntents|visibleTitle|setlists?)\b|\.title\b/i.test(code)) p.push('the voice wording reads a pager, a song, a title or a catalogue; it may only use the already-filtered WatchServiceRun');
    if (!/return \.place\(position: run\.position, total: run\.total, nextLine: run\.nextLine\)/.test(code)) p.push('the place is not taken from WatchServiceRun.nextLine');
    if (!/guard let run else \{ return \.movedUnknownPlace \}/.test(code)) p.push('a move with no published place is not handled');
    if (!/guard let run else \{ return \.noService \}/.test(code)) p.push('a look with no service is not answered .noService');
    return p;
}

function judgeIntents(src) {
    const code = stripSwift(src);
    const p = [];
    const structs = [...code.matchAll(/public struct (\w+): AppIntent \{([\s\S]*?)\n\}\n/g)];
    if (structs.length < 4) p.push('expected four service intents, found ' + structs.length);
    const byName = Object.fromEntries(structs.map((m) => [m[1], m[2]]));
    for (const [name, body] of Object.entries(byName)) {
        if (!/RemoteControlRelayHub\.shared/.test(body)) p.push(name + ' does not go through RemoteControlRelayHub.shared');
        if (/\b(rootViewModel|ServicePaging|SongEntity|songSummariesForIntents|SongID|serviceStepper|catalogue)\b|\.title\b|\.songs\b/i.test(body.replace(/static let title[^\n]*/g, ''))) p.push(name + ' reads a title, song, catalogue or pager of its own');
        if (!/IntentDescription\(/.test(body)) p.push(name + ' has no description for Shortcuts');
    }
    const need = [['NextSongInServiceIntent', /performServiceStep\(\.next\)/], ['PreviousSongInServiceIntent', /performServiceStep\(\.previous\)/]];
    for (const [name, re] of need) {
        if (!byName[name] || !re.test(byName[name])) p.push(name + ' does not step through performServiceStep with the right direction');
        if (byName[name] && !/openAppWhenRun = false/.test(byName[name])) p.push(name + ' opens the app (a step must work without leaving what you are doing)');
    }
    if (!byName.WhatIsNextInServiceIntent || !/reply\(forLook: RemoteControlRelayHub\.shared\.serviceRun\)/.test(byName.WhatIsNextInServiceIntent) || /performServiceStep/.test(byName.WhatIsNextInServiceIntent)) p.push('"what is next" must look without stepping');
    if (!byName.ResumeServiceIntent || /performServiceStep/.test(byName.ResumeServiceIntent) || !/libraryShelf = \.setlists\s+navigationState\.go\(to: \.library\)/.test(byName.ResumeServiceIntent)) p.push('resume must only look, and open the set lists when no service is open');
    const dialog = /var dialog: IntentDialog \{[\s\S]*?\n    \}\n/.exec(code);
    if (!dialog) return p.concat('the spoken sentences are not found');
    for (const c of ['noService', 'place', 'movedUnknownPlace', 'atStart', 'atEnd']) if (!new RegExp('case \\.' + c + '\\b').test(dialog[0])) p.push('no spoken sentence for ' + c);
    if (!/No service is open in iHymns/.test(dialog[0])) p.push('the "no service is open" sentence does not say so plainly');
    return p;
}

function judgeShortcuts(intentsSrc, providerSrc) {
    const names = [...stripSwift(intentsSrc).matchAll(/public struct (\w+): AppIntent/g)].map((m) => m[1]);
    const code = stripSwift(providerSrc, { blankStrings: false });
    const p = [];
    const blocks = [...code.matchAll(/AppShortcut\(\s*intent:\s*(\w+)\(\),\s*phrases:\s*\[([\s\S]*?)\]/g)];
    for (const n of names) if (!blocks.some((b) => b[1] === n)) p.push(n + ' has no App Shortcut, so Siri and the Action button cannot offer it');
    if (blocks.length > 10) p.push(blocks.length + ' App Shortcuts; Apple allows at most 10');
    const seen = new Set();
    for (const b of blocks) {
        for (const ph of [...b[2].matchAll(/"([^"]*)"/g)].map((x) => x[1])) {
            if (!ph.includes('\\(.applicationName)')) p.push('phrase without the app name: ' + ph);
            const key = ph.toLowerCase();
            if (seen.has(key)) p.push('the same phrase is used twice: ' + ph);
            seen.add(key);
        }
    }
    return p;
}

function judgePager(src) {
    const code = stripSwift(src);
    const p = [];
    const pencil = /#if os\(iOS\)\s*\.onPencilDoubleTap\s*\{[\s\S]*?#endif/.exec(code);
    if (!pencil) return p.concat('the Pencil handlers are not inside #if os(iOS)');
    if (!/\.onPencilDoubleTap\s*\{\s*_\s*in\s*if isService \{ go\(\.next\) \}\s*\}/.test(pencil[0])) p.push('double-tap does not call go(.next) only while a service is open');
    if (!/\.onPencilSqueeze\s*\{\s*phase\s*in\s*if isService, case \.ended = phase \{ go\(\.previous\) \}\s*\}/.test(pencil[0])) p.push('squeeze does not call go(.previous) on release only while a service is open');
    return p;
}

function judgeBar(src) {
    const code = stripSwift(src);
    const p = [];
    for (const [id, key] of [['service-previous', 'leftArrow'], ['service-next', 'rightArrow']]) {
        const re = new RegExp('accessibilityIdentifier\\("' + id + '"\\)\\s*#if !os\\(tvOS\\) && !os\\(watchOS\\)\\s*\\.keyboardShortcut\\(\\.' + key + ', modifiers: \\[\\]\\)\\s*#endif');
        if (!re.test(code)) p.push(id + ' has no guarded ' + key + ' keyboard shortcut');
    }
    return p;
}

function judgeCatalog(src) {
    return /during a service/.test(stripSwift(src)) ? [] : ['the Keyboard Shortcuts list does not mention the service arrows'];
}

const hub = read(find('IHFeatures/WatchRelay/RemoteControlRelayHub.swift'));
const voice = read(find('IHFeatures/ServiceVoiceControl.swift'));
const intents = read(find('IHFeatures/AppIntents/ServiceControlIntents.swift'));
const provider = read(find('Apps/iHymns/Sources/IHymnsAppShortcuts.swift'));
const pager = read(find('IHFeatures/SongPagerView.swift'));
const bar = read(find('IHFeatures/ServicePagerBar.swift'));
const catalog = read(find('IHFeatures/KeyboardShortcutsOverlayView.swift'));

check('one step function serves the watch and Siri; no service means no move', judgeHub(hub));
check('the spoken place is only the already-filtered line; no title, pager or catalogue', judgeVoice(voice));
check('the four intents step or look through the hub, own no place, read no title, and say so when none is open', judgeIntents(intents));
check('every service intent has an App Shortcut with the app name and no repeated phrase (max ten)', judgeShortcuts(intents, provider));
check('Apple Pencil double-tap and squeeze use go(_:) only during a service', judgePager(pager));
check('the service bar has guarded left / right arrow keys', judgeBar(bar));
check('the Keyboard Shortcuts list mentions the service arrows', judgeCatalog(catalog));

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('a second stepper call', judgeHub(sub(hub, 'private func executeService(_ step: WatchServiceStep) -> WatchRelayReply {', 'private func executeService(_ step: WatchServiceStep) -> WatchRelayReply {\n        _ = serviceStepper?(step)')));
mustFail('watch reply bypasses performServiceStep', judgeHub(sub(hub, 'switch performServiceStep(step) {', 'switch ServiceStepOutcome.atEnd {')));
mustFail('no .noService answer', judgeHub(sub(hub, 'guard let serviceStepper else { return .noService }', 'guard let serviceStepper else { return .atEnd }')));
mustFail('voice reads a title', judgeVoice(sub(voice, 'return .place(position: run.position, total: run.total, nextLine: run.nextLine)\n        }', 'return .place(position: run.position, total: run.total, nextLine: run.title)\n        }')));
mustFail('voice reads the pager', judgeVoice(sub(voice, 'enum ServiceVoiceControl {', 'enum ServiceVoiceControl {\n    static let p: ServicePaging? = nil')));
mustFail('voice unhandled nil place', judgeVoice(sub(voice, 'guard let run else { return .movedUnknownPlace }', 'let run = run!')));
mustFail('intent keeps its own place', judgeIntents(sub(intents, 'public struct WhatIsNextInServiceIntent: AppIntent {', 'public struct WhatIsNextInServiceIntent: AppIntent {\n    var place: ServicePaging? = nil')));
mustFail('intent reads the catalogue', judgeIntents(sub(intents, 'public struct PreviousSongInServiceIntent: AppIntent {', 'public struct PreviousSongInServiceIntent: AppIntent {\n    @Dependency private var rootViewModel: AppRootViewModel')));
mustFail('step intent opens the app', judgeIntents(sub(intents, 'public static let description = IntentDescription("Moves the open set-list service to the next song.")\n    public static let openAppWhenRun = false', 'public static let description = IntentDescription("Moves the open set-list service to the next song.")\n    public static let openAppWhenRun = true')));
mustFail('next steps the wrong way', judgeIntents(sub(intents, 'performServiceStep(.next)', 'performServiceStep(.previous)')));
mustFail('what-is-next moves', judgeIntents(sub(intents, 'reply(forLook: RemoteControlRelayHub.shared.serviceRun)\n        return .result(dialog: reply.dialog)\n    }\n}\n\n/// "Resume', 'reply(forStep: RemoteControlRelayHub.shared.performServiceStep(.next))\n        return .result(dialog: reply.dialog)\n    }\n}\n\n/// "Resume')));
mustFail('no plain no-service sentence', judgeIntents(sub(intents, 'No service is open in iHymns.', 'Done.')));
mustFail('end sentence missing', judgeIntents(sub(intents, 'case .atEnd:\n            return', 'case .movedUnknownPlace:\n            return')));
mustFail('intent without a shortcut', judgeShortcuts(intents, sub(provider, 'intent: ResumeServiceIntent()', 'intent: JoinServiceByCodeIntent()')));
mustFail('phrase without the app name', judgeShortcuts(intents, sub(provider, '"Next song in \\(.applicationName)"', '"Next song please"')));
mustFail('duplicate phrase', judgeShortcuts(intents, sub(provider, '"Go back a song in \\(.applicationName)"', '"Next hymn in \\(.applicationName)"')));
mustFail('more than ten shortcuts', judgeShortcuts(intents, provider.replace(/(\n\s*AppShortcut\(\s*intent: NextSongInServiceIntent\(\),)/, '\n        AppShortcut(intent: NextSongInServiceIntent(), phrases: ["a \\(.applicationName)"], shortTitle: "a", systemImageName: "a")\n        AppShortcut(intent: NextSongInServiceIntent(), phrases: ["b \\(.applicationName)"], shortTitle: "b", systemImageName: "a")\n        AppShortcut(intent: NextSongInServiceIntent(), phrases: ["c \\(.applicationName)"], shortTitle: "c", systemImageName: "a")$1')));
mustFail('pencil acts with no service', judgePager(sub(pager, '.onPencilDoubleTap { _ in if isService { go(.next) } }', '.onPencilDoubleTap { _ in go(.next) }')));
mustFail('squeeze on start', judgePager(sub(pager, 'case .ended = phase', 'case .active = phase')));
mustFail('pencil bypasses go()', judgePager(sub(pager, '.onPencilDoubleTap { _ in if isService { go(.next) } }', '.onPencilDoubleTap { _ in if isService { paging.step(.next) } }')));
mustFail('pencil outside the iOS guard', judgePager(sub(pager, '#if os(iOS)\n            // Apple Pencil', '#if true\n            // Apple Pencil')));
mustFail('arrow key removed', judgeBar(sub(bar, '.keyboardShortcut(.rightArrow, modifiers: [])', '')));
mustFail('arrow key loses its tvOS guard', judgeBar(sub(bar, '#if !os(tvOS) && !os(watchOS)\n        .keyboardShortcut(.leftArrow', '#if true\n        .keyboardShortcut(.leftArrow')));
mustFail('shortcut list forgets the service', judgeCatalog(sub(catalog, 'during a service', 'while reading')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
