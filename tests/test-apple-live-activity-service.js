/**
 * tests/test-apple-live-activity-service.js - the Lock Screen / Dynamic Island card shows "Song 3 of 7 · Next: ..."
 * while a leader pages through a set list, and never carries a title the build may not show (#2305 phase A3)
 *
 * ELI5
 * ----
 * The little card on the Lock Screen can say which song of the service we are on and what comes next. The "next"
 * words are only ever built from a title that has already been through the public-domain filter, the card is
 * cleared when the pager closes, and the new field is left out of the shared message when there is no service.
 *
 * Detailed (rule #34, #35, #56, #57; decisions D-017..D-020, D-037, D-038)
 * -----------------------------------------------------------------------
 * Swift cannot be compiled by Node, so this reads the source (comments stripped, files found from the tree).
 * Real behaviour is proven by `swift test` (NowSingingServiceRunTests, AppRootViewModelServiceActivityTests).
 * Each check also runs on mutated copies that must turn red. Mutations tried (each red, then restored): the pager
 * passing a raw entry title; the clear on close removed; the field made non-optional; the card view ignoring the
 * service line; the reducer dropping it; the view-model method taking an unfiltered title from the set list.
 *
 * Usage: node tests/test-apple-live-activity-service.js
 */
import { swiftFiles, read, stripSwift, braceBlock, selfTest } from './lib/swift-source.js';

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

function judgeAttributes(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/public\s+let\s+service\s*:\s*ServiceRun\?/.test(code)) p.push('ContentState.service is not an optional ServiceRun (it must be absent when there is no service)');
    if (!/public\s+init\?\(\s*position:\s*Int,\s*total:\s*Int,\s*nextLine:\s*String\)/.test(code)) p.push('ServiceRun has no failable init(position:total:nextLine:)');
    if (!/guard\s+total\s*>\s*0,\s*position\s*>=\s*1,\s*position\s*<=\s*total/.test(code)) p.push('ServiceRun does not reject a place outside 1...total');
    if (/Codable[^{]*\{[^}]*encode\(to/.test(code) && /service\s*,\s*forKey/.test(code) && !/encodeIfPresent/.test(code)) p.push('service is encoded as a literal null');
    return p;
}

function judgeReducer(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/public\s+var\s+service\s*:\s*NowSingingActivityAttributes\.ServiceRun\?/.test(code)) p.push('host context has no service field');
    if (!/service:\s*context\.service/.test(code)) p.push('the reducer does not carry the service line into the card state');
    return p;
}

function judgeWidget(src) {
    const code = stripSwift(src, { blankStrings: false });
    const p = [];
    if ((code.match(/if let service = state\.service/g) || []).length < 2) p.push('the card title and the compact badge do not both show the service line');
    if (!/service\.positionText/.test(code) || !/service\.nextLine/.test(code)) p.push('the card does not show "Song N of M" and the next line');
    return p;
}

function judgeViewModel(src) {
    const code = stripSwift(src);
    const p = [];
    const m = /func\s+hostServiceRunChanged\(_ paging: ServicePaging\?,\s*nextTitle: String\?\)\s*\{/.exec(code);
    const body = m && braceBlock(code, m.index + m[0].length - 1);
    if (!body) return ['hostServiceRunChanged(_:nextTitle:) not found'];
    if (!/guard\s+var\s+context\s*=\s*nowSingingContext/.test(body.text)) p.push('it is not a no-op when this device is not hosting');
    if (!/nextLine\(title:\s*nextTitle\)/.test(body.text)) p.push('the next line is not worded by ServicePaging.nextLine');
    if (/\.title\b|setlists|catalogue/.test(body.text)) p.push('it reads a title itself instead of taking the already-filtered one');
    if (!/syncNowSingingActivity\(\)/.test(body.text)) p.push('it does not push the change to the card');
    return p;
}

function judgePager(src) {
    const code = stripSwift(src);
    const p = [];
    const calls = [...code.matchAll(/hostServiceRunChanged\(([^)]*)\)/g)].map((x) => x[1]);
    if (calls.length < 2) p.push('the pager must call hostServiceRunChanged to update the card and to clear it');
    if ((code.match(/tellLiveActivity\(\)/g) || []).length < 4) p.push('the card is not refreshed on appear, page turn and title load (tellLiveActivity called fewer than 3 times plus its definition)');
    if (!calls.some((c) => /^\s*nil\s*,\s*nextTitle:\s*nil\s*$/.test(c))) p.push('the card is not cleared when the pager closes');
    const live = calls.filter((c) => !/^\s*nil/.test(c));
    if (live.some((c) => !/nextTitle:\s*nextTitleForActivity/.test(c))) p.push('a title other than nextTitleForActivity reaches the card');
    const nt = /private var nextTitleForActivity[^{]*\{([^}]*)\}/.exec(code);
    if (!nt || !/title\(at:/.test(nt[1])) p.push('nextTitleForActivity does not go through title(at:) (the public-domain filter)');
    if (!/ServicePaging\.visibleTitle\(/.test(code)) p.push('title(at:) no longer uses visibleTitle');
    if (!/\.onChange\(of:\s*paging\.pageKey\)/.test(code)) p.push('a page turn does not refresh the card');
    return p;
}

const attrs = read(find('IHLiveActivity/NowSingingActivity.swift'));
const reducer = read(find('IHLiveActivity/NowSingingActivityReducer.swift'));
const widget = read(find('IHLiveActivity/NowSingingLiveActivityWidget.swift'));
const vm = read(find('IHFeatures/AppRootViewModel+LiveActivity.swift'));
const pager = read(find('IHFeatures/SongPagerView.swift'));

check('the card state carries an optional, validated service line', judgeAttributes(attrs));
check('the reducer carries the service line to the card', judgeReducer(reducer));
check('the Lock Screen card and the compact badge show it', judgeWidget(widget));
check('the view-model only words a title it is given and is a no-op when not hosting', judgeViewModel(vm));
check('the pager gives it only filtered titles and clears it on close', judgePager(pager));

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('pager passes a raw entry title', judgePager(sub(pager, 'nextTitle: nextTitleForActivity)', 'nextTitle: liveSetlist?.songs.first?.title)')));
mustFail('clear on close removed', judgePager(sub(pager, 'rootViewModel.hostServiceRunChanged(nil, nextTitle: nil)', '()')));
mustFail('next title skips the filter', judgePager(sub(pager, 'paging.hasNext ? title(at: paging.index + 1) : nil', 'paging.hasNext ? liveSetlist?.songs[paging.index + 1].title : nil')));
mustFail('page turn no longer refreshes', judgePager(sub(pager, '.onChange(of: paging.pageKey) { _, _ in tellLiveActivity(); tellWatch() }', '')));
mustFail('field made non-optional', judgeAttributes(sub(attrs, 'public let service: ServiceRun?', 'public let service: ServiceRun')));
mustFail('place not validated', judgeAttributes(sub(attrs, 'guard total > 0, position >= 1, position <= total else { return nil }', '')));
mustFail('reducer drops the line', judgeReducer(sub(reducer, 'service: context.service', 'service: nil')));
mustFail('card ignores the line', judgeWidget(widget.replace(/if let service = state\.service/g, 'if let service = Optional<NowSingingActivityAttributes.ServiceRun>.none')));
mustFail('view-model reads titles itself', judgeViewModel(sub(vm, 'nextLine: $0.nextLine(title: nextTitle)', 'nextLine: $0.nextLine(title: setlists.first?.songs.first?.title)')));
mustFail('view-model not a no-op when idle', judgeViewModel(sub(vm, 'guard var context = nowSingingContext else { return }', 'var context = nowSingingContext!')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
