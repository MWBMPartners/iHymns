/**
 * tests/test-apple-service-paging.js - the Apple set-list pager keeps its place by SLOT, re-reads the live order,
 * hides titles it may not show, honours "Swipe to change song", and keeps the screen awake (#2305 phase A2)
 *
 * ELI5
 * ----
 * While a leader pages through a set list on an iPhone or iPad, the app must (1) stay on the right copy of a song
 * that appears twice, (2) follow re-orders made elsewhere, (3) never show the title of a song it may not show, (4) only
 * change song on a sideways swipe when the person allows it (it starts allowed), and (5) keep the screen on.
 *
 * Detailed (rule #34, #35, #51)
 * -----------------------------
 * Swift cannot be compiled here, so this reads the source (comments stripped, files found from the tree, every
 * SongPagerView( call site found from the tree). Real behaviour is proven by `swift test` (ServicePagingTests);
 * this guard stops the wiring being quietly removed. Each check runs on the real source and on mutated copies that
 * must turn red. Mutations tried (each red, then restored): pager back to `currentSongId` state; reconcile by song id
 * only; swipe ignoring the setting; keep-awake begin removed; a call site without `slot:`; a title shown without
 * `visibleTitle`; the setting default flipped to false; a 30-point button.
 *
 * Usage: node tests/test-apple-service-paging.js
 */
import { swiftFiles, read, stripSwift, braceBlock, callArguments, selfTest } from './lib/swift-source.js';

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

function judgePaging(src) {
    const code = stripSwift(src);
    const p = [];
    const rec = /func\s+reconcile\(to\s+newIds[^{]*\{/.exec(code);
    const body = rec && braceBlock(code, rec.index + rec[0].length - 1);
    if (!body) return ['reconcile(to:) not found'];
    if (!/oldCopy/.test(body.text) || !/candidates\[oldCopy\]/.test(body.text)) p.push('reconcile does not keep the same COPY of the song');
    if (/firstIndex\(of:/.test(body.text)) p.push('reconcile finds the place by song id (firstIndex)');
    if (!/isDetached\s*=\s*true/.test(body.text)) p.push('a removed song is not marked detached');
    if (!/guard\s+scope\s*==\s*\.publicDomain/.test(code) || !/catalogueIds\.contains\(songId\)/.test(code)) p.push('visibleTitle does not hide titles in the public-domain scope');
    if (!/var\s+pageKey/.test(code)) p.push('no pageKey (song plus copy)');
    return p;
}

function judgePager(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/@State\s+private\s+var\s+paging\s*:\s*ServicePaging/.test(code)) p.push('pager state is not a ServicePaging slot');
    if (/@State\s+private\s+var\s+currentSongId/.test(code)) p.push('pager still keeps a bare current song id');
    if (/context\.(nextId|previousId)\(/.test(code)) p.push('pager steps by song id through the context');
    if (!/\.id\(paging\.pageKey\)/.test(code)) p.push('page identity is not song plus copy');
    if (!/\.onChange\(of:\s*liveIds\)/.test(code) || !/rootViewModel\.setlists\.first/.test(code)) p.push('the order is not re-read live from the set list');
    if (!/paging\.reconcile\(to:/.test(code)) p.push('live order changes are not reconciled');
    const sw = /private var swipeGesture[^{]*\{/.exec(code);
    const swBody = sw && braceBlock(code, sw.index + sw[0].length - 1);
    if (!swBody || (swBody.text.match(/swipeToChangeSong/g) || []).length < 2) p.push('the swipe (drag and end) does not both honour swipeToChangeSong');
    if (!/ServicePaging\.visibleTitle\(/.test(code)) p.push('titles are not filtered through visibleTitle');
    if (!/onAppear \{ onScreen = true; if isService \{ KeepAwakeLedger\.shared\.hold\(awakeOwner\)/.test(code) || !/KeepAwakeLedger\.shared\.release\(awakeOwner\)/.test(code) || /ServiceKeepAwake\.forThisPlatform/.test(code) || !/phase == \.background \{\s*KeepAwakeLedger\.shared\.release/.test(code)) p.push('keep-awake is not held on the shared ledger under its own owner name, released on leaving and in the background, and resumed');
    if (!/sensoryFeedback\(/.test(code)) p.push('no haptics');
    return p;
}

function judgeCallSites(pairs) {
    const p = [];
    let n = 0;
    for (const [f, src] of pairs) {
        if (f.endsWith('/SongPagerView.swift')) continue;
        for (const call of callArguments(stripSwift(src), 'SongPagerView')) {
            n++;
            if (!/setlistId:/.test(call.args) || !/slot:/.test(call.args)) p.push(f.split('/').pop() + ' builds a SongPagerView without setlistId and slot');
        }
    }
    if (n === 0) p.push('no SongPagerView call sites found');
    return p;
}

function judgeBar(src) {
    const code = stripSwift(src);
    const p = [];
    if ((code.match(/minHeight:\s*44/g) || []).length < 3) p.push('fewer than three controls guarantee 44 points');
    if ((code.match(/accessibilityLabel\(/g) || []).length < 4) p.push('missing accessibility labels');
    if (!/isAccessibilitySize/.test(code)) p.push('does not re-flow for large text');
    return p;
}

function judgeSetting(store, settingsView) {
    const p = [];
    if (!/object\(forKey:\s*Keys\.swipeToChangeSong\)\s+as\?\s+Bool\s+\?\?\s+true/.test(stripSwift(store))) p.push('Swipe to change song does not start on');
    if (!/Toggle\("Swipe to Change Song"/.test(stripSwift(settingsView, { blankStrings: false }))) p.push('no Swipe to Change Song toggle in Settings');
    return p;
}

const pagingSrc = read(find('IHFeatures/ServicePaging.swift'));
const pagerSrc = read(find('IHFeatures/SongPagerView.swift'));
const barSrc = read(find('IHFeatures/ServicePagerBar.swift'));
const storeSrc = read(find('IHFeatures/IHSettingsStore.swift'));
const viewSrc = read(find('IHFeatures/SettingsView.swift'));

check('ServicePaging keeps the place by slot and copy, and hides titles it may not show', judgePaging(pagingSrc));
check('SongPagerView pages by slot, re-reads the live order, honours the setting, keeps awake', judgePager(pagerSrc));
check('every SongPagerView call site passes the set list and the slot', judgeCallSites(appFiles.map((f) => [f, read(f)])));
check('the bottom bar has 44-point controls, labels and large-text layout', judgeBar(barSrc));
check('Swipe to change song starts on and is in Settings', judgeSetting(storeSrc, viewSrc));

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('pager back to a bare song id', judgePager(sub(pagerSrc, '@State private var paging: ServicePaging', '@State private var paging: ServicePaging\n    @State private var currentSongId: SongID')));
mustFail('pager steps through the context', judgePager(sub(pagerSrc, 'let result = paging.step(direction)', 'let result = (context.nextId(after: paging.currentSongId), paging.step(direction)).1')));
mustFail('reconcile by song id', judgePaging(sub(pagingSrc, 'pick = candidates[oldCopy]', 'pick = newIds.firstIndex(of: current)!')));
mustFail('removed song not detached', judgePaging(sub(pagingSrc, 'isDetached = true', 'isDetached = false')));
mustFail('titles not filtered', judgePaging(sub(pagingSrc, 'guard scope == .publicDomain else { return title }', 'return title')));
mustFail('swipe ignores the setting', judgePager(pagerSrc.replace(/IHSettingsStore\(\)\.swipeToChangeSong/g, 'true')));
mustFail('keep-awake begin removed', judgePager(sub(pagerSrc, 'KeepAwakeLedger.shared.hold(awakeOwner); tellLiveActivity(); startWatchService() }', '() }')));
mustFail('title shown without the filter', judgePager(sub(pagerSrc, 'ServicePaging.visibleTitle(', 'Optional(')));
mustFail('a call site without slot', judgeCallSites(appFiles.map((f) => [f, f.endsWith('/SetlistDetailView.swift') ? read(f).replace(', slot: request.slot', '') : read(f)])));
mustFail('setting starts off', judgeSetting(sub(storeSrc, 'as? Bool ?? true', 'as? Bool ?? false'), viewSrc));
mustFail('a 30-point button', judgeBar(barSrc.replace(/minHeight: 44/g, 'minHeight: 30')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
