/**
 * tests/test-apple-watch-service.js - the Apple Watch shows and drives a running set-list service, rides the
 * EXISTING watch link, and never carries a title the build may not show (#2305 phase A4)
 *
 * ELI5
 * ----
 * On the watch you see "Song 3 of 7" and what comes next, press big Previous / Next (or turn the Digital Crown)
 * and the phone's set-list pager moves. The "next" words are made on the phone from a title that already passed
 * the public-domain filter, so the watch is never told a title it may not show. The commands ride the same watch
 * link as the TV remote (one more case each, not a second link).
 *
 * Detailed (rules #34, #35, #51, #56, #57; decisions D-017..D-020, D-037, D-038)
 * ------------------------------------------------------------------------------
 * Swift cannot be compiled by Node, so this reads the source (comments stripped, files found from the tree).
 * Real behaviour is proven by `swift test` (WatchServiceDisplayTests, WatchServiceHubTests, the codec and rules
 * tests) and by building the iHymnsWatch and iHymns schemes. Each check also runs on mutated copies that must turn
 * red. Mutations tried (each red, then restored): a TV intent for a service command; the service route moved
 * after the TV phase check; the pager passing a raw title to the watch; the clear on close removed; the stepper
 * not publishing before it returns; the place made unvalidated; the hub dropping the service line from the merge;
 * the crown screen losing its pager, haptics, always-on or VoiceOver handling; a second send path in the view.
 *
 * Usage: node tests/test-apple-watch-service.js
 */
import { swiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.join('\n        '));
}
const appFiles = swiftFiles().filter((f) => !/(^|\/)Tests\//.test(f));
const find = (suffix) => {
    const hit = appFiles.filter((f) => f.endsWith(suffix));
    if (hit.length !== 1) throw new Error('expected exactly one ' + suffix + ', found ' + hit.length);
    return hit[0];
};

function judgeMessages(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/case\s+servicePrevious/.test(code) || !/case\s+serviceNext/.test(code)) p.push('the watch command set has no servicePrevious / serviceNext');
    if (!/public\s+static\s+let\s+current\s*=\s*1\b/.test(code)) p.push('the protocol version moved: service commands must ride version 1 (additive)');
    if (!/public\s+init\?\(\s*position:\s*Int,\s*total:\s*Int,\s*nextLine:\s*String\)/.test(code)) p.push('WatchServiceRun has no failable init(position:total:nextLine:)');
    if (!/guard\s+total\s*>\s*0,\s*position\s*>=\s*1,\s*position\s*<=\s*total/.test(code)) p.push('WatchServiceRun does not reject a place outside 1...total');
    if (!/WatchServiceRun\(position:\s*position,\s*total:\s*total,\s*nextLine:\s*nextLine\)\s*else\s*\{\s*throw/.test(code)) p.push('decoding does not re-check the place (a damaged message could draw "Song 9 of 3")');
    if (!/public\s+var\s+service\s*:\s*WatchServiceRun\?/.test(code)) p.push('the snapshot has no optional service field');
    if (!/case\s+noService/.test(code) || !/case\s+atStart/.test(code) || !/case\s+atEnd/.test(code)) p.push('the reply reasons lack noService / atStart / atEnd');
    if (/struct\s+WatchServiceRun[^{]*\{[^}]*\b(title|songId|songRef)\b/.test(code)) p.push('WatchServiceRun carries a title or song id; it may only carry the already-worded next line');
    return p;
}

function judgeRules(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/case\s+\.servicePrevious,\s*\.serviceNext:\s*return\s+nil/.test(code)) p.push('a service command can become a TV intent');
    const route = /static func route\([\s\S]*?\n    \}\n/.exec(code);
    if (!route) return p.concat('route(_:coordinatorPhase:) not found');
    const iService = route[0].indexOf('serviceStep(for: command)');
    const iPhase = route[0].indexOf('guard let coordinatorPhase');
    if (iService < 0 || iPhase < 0 || iService > iPhase) p.push('a service step is not routed before the TV phase check (it would depend on the TV)');
    if (!/case\s+service\(WatchServiceStep\)/.test(code)) p.push('no .service route');
    if (!/merged\.service\s*=\s*service/.test(code)) p.push('the merge does not lay the service line over the TV picture');
    return p;
}

function judgeHub(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/case\s+\.service\(let step\):\s*return\s+executeService\(step\)/.test(code)) p.push('the hub does not hand a service route to executeService');
    const m = /private func executeService[\s\S]*?\n    \}\n/.exec(code);
    if (!m) return p.concat('executeService not found');
    if (!/reason:\s*\.noService/.test(m[0]) || !/reason:\s*\.atStart/.test(m[0]) || !/reason:\s*\.atEnd/.test(m[0])) p.push('executeService does not answer noService / atStart / atEnd honestly');
    if (!/service:\s*serviceRun/.test(code)) p.push('republish does not pass the service line into the merge');
    if (!/func\s+clearService\(\)[\s\S]*?serviceStepper\s*=\s*nil[\s\S]*?publishService\(nil\)/.test(code)) p.push('clearService does not drop both the stepper and the place');
    return p;
}

function judgePager(src) {
    const code = stripSwift(src);
    const p = [];
    const publishes = [...code.matchAll(/publishService\(([^\n]*)\)/g)].map((x) => x[1]);
    if (publishes.length !== 1 || !/watchRun\(nextTitle:\s*nextTitleForActivity\)/.test(publishes[0])) p.push('the watch is given something other than paging.watchRun(nextTitle: nextTitleForActivity) (the filtered title)');
    if (!/RemoteControlRelayHub\.shared\.clearService\(\)/.test(code)) p.push('closing the pager does not clear the watch');
    const start = /private func startWatchService\(\)[\s\S]*?\n    \}\n/.exec(code);
    if (!start) return p.concat('startWatchService not found');
    if (!/registerServiceStepper/.test(start[0])) p.push('the pager never registers a stepper');
    const stepper = /registerServiceStepper\s*\{[\s\S]*?return result/.exec(start[0]);
    if (!stepper || !/tellWatch\(\)[\s\S]*return result/.test(stepper[0])) p.push('the stepper does not publish the new place before it returns (the watch would see the old one)');
    if (!/go\(step == \.next \? \.next : \.previous\)/.test(start[0])) p.push('the stepper does not use the same go(_:) the buttons and swipe use');
    if (!/\.onChange\(of:\s*paging\.pageKey\)\s*\{\s*_,\s*_\s*in\s*tellLiveActivity\(\);\s*tellWatch\(\)/.test(code)) p.push('a page turn does not refresh the watch');
    if (!/\.onChange\(of:\s*liveTitlesKey\)\s*\{\s*_,\s*_\s*in\s*tellLiveActivity\(\);\s*tellWatch\(\)/.test(code)) p.push('a title loading late does not refresh the watch');
    return p;
}

function judgePaging(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/func\s+watchRun\(nextTitle:\s*String\?\)\s*->\s*WatchServiceRun\?\s*\{[^}]*nextLine\(title:\s*nextTitle\)/.test(code)) p.push('watchRun does not word the line with nextLine(title:)');
    return p;
}

function judgeView(view, display) {
    const v = stripSwift(view);
    const d = stripSwift(display);
    const p = [];
    if (!/digitalCrownRotation\(/.test(v) || !/CrownPager/.test(v)) p.push('no Digital Crown paging through CrownPager');
    if (!/\.focusable\(\)/.test(v)) p.push('the crown screen is not focusable (the crown would do nothing)');
    if (!/isLuminanceReduced/.test(v) || !/if\s+!isDimmed/.test(v)) p.push('no always-on (dimmed) handling');
    if (!/accessibilityLabel\(display\.accessibilityLabel\)/.test(v) || !/accessibilityElement\(children:\s*\.combine\)/.test(v)) p.push('position and next line are not one VoiceOver element');
    if (!/accessibilityLabel\(label\)/.test(v)) p.push('the Previous / Next buttons have no VoiceOver label');
    if (!/AccessibilityNotification\.Announcement/.test(v)) p.push('a move is not announced to VoiceOver');
    if (!/sensoryFeedback\([^)]*serviceMoveTick/.test(v) || !/sensoryFeedback\([^)]*serviceEdgeTick/.test(v)) p.push('no haptic for a move and for a refused step');
    const sends = [...v.matchAll(/controller\.send\(([^)]*)\)/g)].map((x) => x[1].trim());
    if (sends.some((s) => !/^\.service(Next|Previous)$|^step == \.next \? \.serviceNext : \.servicePrevious$/.test(s))) p.push('the service screen sends something other than the two service commands');
    if (/\.title\b|songRef|visibleTitle|\.songs\b|catalogue/i.test(v + d)) p.push('the watch screen reads a title or song id itself instead of showing the line the phone sent');
    if (!/\.frame\([^)]*minHeight:\s*(5\d|[6-9]\d)/.test(v)) p.push('the Previous / Next buttons are smaller than 50 points tall');
    return p;
}

function judgeRemoteView(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/if let run = controller\.snapshot\.service/.test(code) || !/WatchServiceView\(/.test(code)) p.push('the watch screen does not show the service when one is running');
    if (!/tvRemote|tvRemoteBody/.test(code)) p.push('the TV remote is no longer reachable during a service');
    return p;
}

function judgeController(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/serviceMoveTick\s*\+=\s*1/.test(code) || !/serviceEdgeTick\s*\+=\s*1/.test(code)) p.push('the controller never ticks the haptic counters');
    if (!/WatchRelayRules\.serviceStep\(for:\s*command\)\s*!=\s*nil/.test(code)) p.push('haptics are not tied to a service command');
    if (!/WatchServiceDisplay\.notice\(for:\s*reply\.reason\)/.test(code)) p.push('refused steps show no notice');
    return p;
}

const messages = read(find('IHLive/WatchRelay/WatchRelayMessages.swift'));
const rules = read(find('IHLive/WatchRelay/WatchRelayRules.swift'));
const hub = read(find('IHFeatures/WatchRelay/RemoteControlRelayHub.swift'));
const pager = read(find('IHFeatures/SongPagerView.swift'));
const paging = read(find('IHFeatures/ServicePaging.swift'));
const view = read(find('IHFeatures/WatchRelay/WatchServiceView.swift'));
const display = read(find('IHLive/WatchRelay/WatchServiceDisplay.swift'));
const remote = read(find('IHFeatures/WatchRelay/WatchRemoteView.swift'));
const controller = read(find('IHFeatures/WatchRelay/WatchRemoteController.swift'));

check('the existing watch link carries the service commands, line and reasons (version unchanged, place validated)', judgeMessages(messages));
check('a service step is never a TV intent and routes before the TV phase', judgeRules(rules));
check('the hub answers service steps honestly and merges the line', judgeHub(hub));
check('the pager gives the watch only the filtered next title, publishes before replying and clears on close', judgePager(pager));
check('the next line is worded by ServicePaging.nextLine', judgePaging(paging));
check('the watch screen: crown, always-on, VoiceOver, haptics, big buttons, no title of its own', judgeView(view, display));
check('the watch shows the service first and keeps the TV remote one tap away', judgeRemoteView(remote));
check('the controller ticks haptics from service answers and words refusals', judgeController(controller));

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('a TV intent for a service command', judgeRules(sub(rules, 'case .servicePrevious, .serviceNext: return nil', 'case .servicePrevious, .serviceNext: return .nextComponent')));
mustFail('service route after the TV phase check', judgeRules(sub(sub(rules, 'if let step = serviceStep(for: command) { return .service(step) }', ''), 'switch coordinatorPhase {', 'if let step = serviceStep(for: command) { return .service(step) }\n        switch coordinatorPhase {')));
mustFail('merge drops the service line', judgeRules(sub(rules, 'merged.service = service', 'merged.service = nil')));
mustFail('place not validated', judgeMessages(sub(messages, 'guard total > 0, position >= 1, position <= total else { return nil }', '')));
mustFail('decode does not re-check the place', judgeMessages(sub(messages, 'guard let run = WatchServiceRun(position: position, total: total, nextLine: nextLine) else {', 'guard let run = Optional(WatchServiceRun(position: 1, total: 1, nextLine: nextLine)!) else {')));
mustFail('protocol version bumped', judgeMessages(sub(messages, 'public static let current = 1', 'public static let current = 2')));
mustFail('service run carries a title', judgeMessages(sub(messages, 'public let nextLine: String\n\n    public init?', 'public let nextLine: String\n    public let title: String = ""\n\n    public init?')));
mustFail('hub forgets the line', judgeHub(sub(hub, 'service: serviceRun', 'service: nil')));
mustFail('hub never says noService', judgeHub(sub(hub, 'reason: .noService', 'reason: .noSavedTV')));
mustFail('clear leaves the stepper', judgeHub(sub(hub, 'serviceStepper = nil\n        publishService(nil)', 'publishService(nil)')));
mustFail('pager passes a raw title', judgePager(sub(pager, 'paging.watchRun(nextTitle: nextTitleForActivity)', 'paging.watchRun(nextTitle: liveSetlist?.songs.first?.title)')));
mustFail('clear on close removed', judgePager(sub(pager, 'RemoteControlRelayHub.shared.clearService()', '')));
mustFail('stepper does not publish first', judgePager(sub(pager, 'let result = go(step == .next ? .next : .previous)\n            tellWatch()', 'let result = go(step == .next ? .next : .previous)')));
mustFail('page turn does not refresh the watch', judgePager(sub(pager, '.onChange(of: paging.pageKey) { _, _ in tellLiveActivity(); tellWatch() }', '.onChange(of: paging.pageKey) { _, _ in tellLiveActivity() }')));
mustFail('watchRun skips nextLine', judgePaging(sub(paging, 'nextLine: nextLine(title: nextTitle))', 'nextLine: nextTitle ?? "")')));
mustFail('crown removed', judgeView(sub(view, '.digitalCrownRotation(', '.focusableCrown('), display));
mustFail('always-on handling removed', judgeView(sub(view, 'if !isDimmed {', 'if true {'), display));
mustFail('VoiceOver element split', judgeView(sub(view, '.accessibilityElement(children: .combine)', ''), display));
mustFail('haptics removed', judgeView(sub(view, '.sensoryFeedback(.warning, trigger: controller.serviceEdgeTick)', ''), display));
mustFail('screen sends a TV command', judgeView(sub(view, 'controller.send(.serviceNext)\n                        }', 'controller.send(.nextComponent)\n                        }'), display));
mustFail('screen reads a title itself', judgeView(sub(view, 'Text(display.nextText)', 'Text(controller.snapshot.songRef ?? "")'), display));
mustFail('buttons too small', judgeView(sub(view, 'minHeight: 56', 'minHeight: 30'), display));
mustFail('service screen not shown', judgeRemoteView(sub(remote, 'if let run = controller.snapshot.service {', 'if let run = Optional<WatchServiceRun>.none {')));
mustFail('controller never ticks', judgeController(sub(controller, 'serviceMoveTick += 1', '')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
