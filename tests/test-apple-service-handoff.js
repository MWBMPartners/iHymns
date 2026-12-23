/**
 * tests/test-apple-service-handoff.js - Handoff continues a running set-list service on another Apple
 * device, carrying ONLY the set list id and the slot (#2305 phase A6)
 *
 * ELI5
 * ----
 * Start a service on the iPhone, pick up the iPad, and the same set list opens on the same slot. What
 * travels is two small facts (which set list, which place). Never a title and never words. The other
 * device looks the song up in its own copy, and if it cannot find the set list it starts nothing.
 *
 * Detailed (rules #51, #54, #56, #57; decisions D-017..D-020, D-037, D-038)
 * ------------------------------------------------------------------------
 * Swift cannot be compiled by Node, so this reads the source (comments stripped, files found from the tree).
 * Real behaviour is proven by `swift test` (ServiceHandoffTests) and by building the iHymns, iHymnsTV and
 * iHymnsWatch schemes. Each check also runs on mutated copies that must turn red. Mutations tried (each
 * red, then restored): a title in the activity; a web address in the activity; a third key; the receiver
 * matching by song id instead of slot; a guessed slot clamp; a missing set list that starts something; no
 * validation of the incoming id or slot; the advertising moved out of the pager; a second place that
 * advertises the service; the song page advertising on top of the service; the receiver reading titles;
 * the receiver starting a service for a missing set list; a missing plist entry going unnoticed.
 *
 * The app's Info.plist must also list the activity type under NSUserActivityTypes for another device to
 * be offered it. That is a project-file change waiting on the owner (see the plan status); this guard
 * checks the entry if present (it must be exactly our type) and prints a NOTE when it is absent.
 *
 * Usage: node tests/test-apple-service-handoff.js
 */
import fs from 'fs';
import path from 'path';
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

function judgeCore(src) {
    const code = stripSwift(src);
    const p = [];
    const info = /public static func userInfo\([^)]*\) -> \[String: Any\] \{[\s\S]*?\n    \}\n/.exec(code);
    if (!info) return p.concat('userInfo not found');
    if (!/\[setlistIdKey: setlistId, slotKey: slot\]/.test(info[0])) p.push('the activity must carry exactly the set list id and the slot');
    if (/title|lyric|name|webpageURL|songId|SongID/i.test(info[0])) p.push('the activity data names a title, words, a song or a web address');
    if (/\.title\b|webpageURL|\bSongSummary\b|\blyric/i.test(code)) p.push('the handoff file touches a title, words or a web address');
    const keys = [...code.matchAll(/public static let (\w+Key) = /g)].map((m) => m[1]);
    if (keys.length !== 2) p.push('expected exactly two data keys, found ' + keys.length);
    if (!/public static let activityType = "app\.ihymns\.service"/.test(code)) p.push('the activity type is not app.ihymns.service');
    const tgt = /public static func target\(from [\s\S]*?\n    \}\n/.exec(code);
    if (!tgt) return p.concat('target(from:) not found');
    if (!/isPlausibleId\(id\)/.test(tgt[0]) || !/\(0\.\.\.maxSlot\)\.contains\(slot\)/.test(tgt[0])) p.push('an incoming id and slot are not checked');
    if (!/as\? Int/.test(tgt[0]) || !/as\? String/.test(tgt[0])) p.push('incoming values are not type-checked');
    const res = /public static func resolve\([\s\S]*?\n    \}\n/.exec(code);
    if (!res) return p.concat('resolve not found');
    if (!/songs\.indices\.contains\(target\.slot\)/.test(res[0]) || !/setlist\.songs\[target\.slot\]\.songId/.test(res[0])) p.push('the song is not taken from this device\'s own list at the slot');
    if (/firstIndex|\.first\(where: \{ \$0\.songId|min\(|max\(|clamp/.test(res[0].replace(/setlists\.first\(where: \{ \$0\.id == target\.setlistId \}\)/, ''))) p.push('the place is guessed (by song id or by clamping) instead of taken by slot');
    if (!/return \.missing/.test(res[0]) || !/return \.openSetlist\(setlist\.id\)/.test(res[0])) p.push('a missing set list or slot is not answered without starting anything');
    return p;
}

function judgeSites(files) {
    const p = [];
    const adv = files.filter(([, c]) => /\.userActivity\(ServiceHandoff\.activityType\)/.test(c));
    if (adv.length !== 1 || !adv[0][0].endsWith('IHFeatures/ServiceHandoff.swift')) p.push('the service must be advertised from exactly one place (ServiceHandoff.swift), found ' + adv.map(([f]) => f).join(', '));
    const rec = files.filter(([, c]) => /onContinueUserActivity\(ServiceHandoff\.activityType\)/.test(c));
    if (rec.length !== 1) p.push('the service must be received from exactly one place, found ' + rec.length);
    const raw = files.filter(([f, c]) => !f.endsWith('ServiceHandoff.swift') && /"app\.ihymns\.service"/.test(c));
    if (raw.length) p.push('the activity type is typed outside ServiceHandoff.swift: ' + raw.map(([f]) => f).join(', '));
    return p;
}

function judgePager(src) {
    const code = stripSwift(src);
    return /\.serviceHandoff\(setlistId: setlistId, slot: paging\.index\)/.test(code) ? [] : ['SongPagerView does not advertise the service at its current slot'];
}

function judgeSongPage(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/@Environment\(\\\.serviceHandoffOwnsActivity\)/.test(code)) p.push('the song page does not know a service owns the activity');
    if (!/if let webpageURL, !serviceOwns/.test(code)) p.push('the song page still advertises while a service owns the activity');
    return p;
}

function judgeReceiver(src) {
    const code = stripSwift(src);
    const p = [];
    const fn = /private func continueService\([\s\S]*?\n    \}\n/.exec(code);
    if (!fn) return p.concat('continueService not found in the window root');
    if (!/ServiceHandoff\.resolve\(target, in: rootViewModel\.setlists\)/.test(fn[0])) p.push('the receiver does not decide from this device\'s own set lists');
    if (/\.title\b|SongSummary|title:/.test(fn[0])) p.push('the receiver reads a title');
    const miss = /case \.missing:\s*([^\n]*)\n/.exec(fn[0]);
    if (!miss || !/^navigationState\.selectedSection = \.setlists\s*$/.test(miss[1].trim())) p.push('a missing set list must only show the set lists, and start nothing');
    if (!/\.onContinueService \{ continueService\(\$0\) \}/.test(code)) p.push('the window root does not receive a handed-off service');
    return p;
}

function judgePlist(plists) {
    const p = [];
    for (const [f, c] of plists) {
        const m = /<key>NSUserActivityTypes<\/key>\s*<array>([\s\S]*?)<\/array>/.exec(c);
        if (!m) continue;
        if (!/<string>app\.ihymns\.service<\/string>/.test(m[1])) p.push(f + ' lists activity types but not app.ihymns.service');
    }
    return p;
}

const core = read(find('IHFeatures/ServiceHandoff.swift'));
const pager = read(find('IHFeatures/SongPagerView.swift'));
const song = read(find('IHFeatures/SongDetailView+Handoff.swift'));
const root = read(find('IHFeatures/WindowRootView.swift'));
const sites = appFiles.map((f) => [f, stripSwift(read(f))]);
const plists = appFiles.length ? ['appApple/Apps/iHymns/Generated/Info.plist'].filter((f) => fs.existsSync(path.resolve(f)) || fs.existsSync(path.resolve('..', f))).map((f) => [f, read(f)]) : [];

check('the activity carries only the set list id and the slot, and incoming data is validated; the song comes from this device by slot', judgeCore(core));
check('advertised and received from one place each; the type is typed once', judgeSites(sites));
check('the pager advertises the service at its current slot', judgePager(pager));
check('the song page steps aside while a service owns the activity', judgeSongPage(song));
check('the receiver decides from its own set lists and starts nothing when the set list is missing', judgeReceiver(root));
check('Info.plist, where it lists activity types, lists ours', judgePlist(plists));
const declared = plists.some(([, c]) => /app\.ihymns\.service/.test(c));
if (!declared) console.log('  NOTE  Info.plist has no NSUserActivityTypes entry for app.ihymns.service yet: another device is not offered the service until the owner approves that project-file edit.');

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('a title in the activity', judgeCore(sub(core, '[setlistIdKey: setlistId, slotKey: slot]', '[setlistIdKey: setlistId, slotKey: slot, "title": "x"]')));
mustFail('a web address in the activity', judgeCore(sub(core, 'public enum ServiceHandoff {', 'public enum ServiceHandoff {\n    static let u = activity.webpageURL')));
mustFail('a third data key', judgeCore(sub(core, 'public static let slotKey = "slot"', 'public static let slotKey = "slot"\n    public static let titleKey = "t"')));
mustFail('matching by song id', judgeCore(sub(core, 'setlist.songs[target.slot].songId', 'setlist.songs.first(where: { $0.songId == x })!.songId')));
mustFail('a guessed clamp', judgeCore(sub(core, 'guard setlist.songs.indices.contains(target.slot) else { return .openSetlist(setlist.id) }', 'let s = min(target.slot, setlist.songs.count - 1); guard setlist.songs.indices.contains(s) else { return .openSetlist(setlist.id) }\n        _ = setlist.songs.indices.contains(target.slot)')));
mustFail('a missing set list that starts something', judgeCore(sub(core, 'else { return .missing }', 'else { return .openSetlist("x") }')));
mustFail('no id check', judgeCore(sub(core, 'isPlausibleId(id), ', '')));
mustFail('no slot range check', judgeCore(sub(core, '(0...maxSlot).contains(slot)', 'slot >= 0')));
mustFail('the activity type changed', judgeCore(sub(core, '"app.ihymns.service"', '"app.ihymns.svc"')));
mustFail('the pager stops advertising', judgePager(sub(pager, '.serviceHandoff(setlistId: setlistId, slot: paging.index)', '')));
mustFail('a second advertiser', judgeSites([...sites, ['x/Other.swift', 'x.userActivity(ServiceHandoff.activityType) { _ in }']]));
mustFail('the type typed elsewhere', judgeSites([...sites, ['x/Other.swift', 'let t = "app.ihymns.service"']]));
mustFail('song page advertises over the service', judgeSongPage(sub(song, 'if let webpageURL, !serviceOwns', 'if let webpageURL')));
mustFail('receiver reads a title', judgeReceiver(sub(root, 'case .missing:', 'case .missing where target.title != nil:')));
mustFail('receiver starts a service for a missing set list', judgeReceiver(sub(root, '        case .missing:\n            navigationState.selectedSection = .setlists', '        case .missing:\n            navigationState.show(.setlist(target.setlistId), in: .setlists)')));
mustFail('receiver ignores this device\'s set lists', judgeReceiver(sub(root, 'ServiceHandoff.resolve(target, in: rootViewModel.setlists)', 'ServiceHandoff.resolve(target, in: [])')));
mustFail('wrong plist entry', judgePlist([['Info.plist', '<key>NSUserActivityTypes</key><array><string>other</string></array>']]));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
