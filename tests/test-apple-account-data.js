/**
 * tests/test-apple-account-data.js - the Apple "Download my data" and "My requests" screens keep their
 * promises (accounts phase A4, #2300; rules #54, #56, #35, #60; decisions D-036, D-046)
 *
 * ELI5
 * ----
 * The data download makes a file that holds a person's private details. The easy mistakes are leaving that file
 * lying in the temporary folder, keeping all 32 MB in memory, showing the server's own sentence, or showing
 * "Open song" for a song the person may not read. This guard reads the Swift source and checks all of that, then
 * breaks copies of the source to prove each check can fail.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Screens are FOUND from the tree: an app Swift file that calls `rootViewModel.prepareAccountExport(` (the
 * download) or `rootViewModel.loadMySongRequests(` (the requests list). Comments are stripped first.
 *   1. Both screens: decide from `AccountRefusal(` and word problems through `AccountDataMessages.`; never read a
 *      server sentence; every Button has a title or label closure; one platform gate naming iOS, macOS and
 *      visionOS only; never open the website, touch the Keychain or reach the sign-in.
 *   2. Download: `AccountExportFile.remove(` is reached from `discard()`, and `discard()` is called from
 *      `onDisappear`, from the share finish handler (`completionWithItemsHandler`), from `finish(`, which every
 *      save-panel branch uses; the Mac panel copies the file out and finishes on success AND on cancel;
 *      `sweepStale(` runs on appear; the screen stores no `Data`.
 *   3. The file core: the cap equals the server's `ACCOUNT_EXPORT_MAX_TOTAL_BYTES` (32 MiB), is checked before
 *      anything is written, a failed write removes its folder, no property holds `Data`, and `accountExport(` is
 *      called from one place in the app.
 *   4. Requests: loaded through the view model, marked seen through `markSongRequestsSeen`, the dot comes from
 *      `updated`, "Open song" needs the server's `canOpenSong`, goes through `pendingDeepLink` and never a URL,
 *      and an unknown status word is never shown.
 *   5. The account screen offers both entries only under the platform gate and `offersAccountData`.
 *   6. Privacy wording: the key phrases of the download text appear on `includes/pages/privacy.php`.
 *   7. Agreement with the server: the status words equal the website's; `account_export_unavailable` is known;
 *      the requests answer still carries `canOpenSong`, `updated` and `messageToRequester`; the rate limit the
 *      wording promises ("a few times an hour") still exists.
 *   8. Self-tests: every rule is run on a broken copy and must report a problem.
 *
 * Usage: node tests/test-apple-account-data.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { appSwiftFiles, read, stripSwift, callArguments, REPO, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 900) : ''));
}

const web = (p) => fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', p), 'utf8');
const files = appSwiftFiles();
const strip = (rel, blank = false) => stripSwift(read(rel), { blankStrings: blank });
const mutate = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };

const downloadFiles = files.filter((f) => /rootViewModel\.prepareAccountExport\(/.test(strip(f, true)));
const requestFiles = files.filter((f) => /rootViewModel\.loadMySongRequests\(/.test(strip(f, true)));
const nameOf = (list, n) => list.find((f) => f.endsWith('/' + n));
const screens = {
    download: nameOf(downloadFiles, 'DownloadMyDataView.swift'),
    requests: nameOf(requestFiles, 'MyRequestsView.swift'),
};
check('found one download screen and one requests screen from the tree', downloadFiles.length === 1 && requestFiles.length === 1 && screens.download && screens.requests, downloadFiles.concat(requestFiles).join(', '));
const dlCode = strip(screens.download, false);
const rqCode = strip(screens.requests, false);

/* ---------- 1: both screens ---------- */
function judgeScreen(code) {
    const problems = [];
    if (!/AccountRefusal\(/.test(code)) problems.push('does not decide from AccountRefusal(');
    if (!/AccountDataMessages\./.test(code)) problems.push('does not word problems through AccountDataMessages');
    if (/\.localizedDescription|\berror\.message\b|\.message\b|case \.server\([^)]*let\s+\w+/.test(code)) problems.push('reads a server or error sentence');
    for (const call of callArguments(code, 'Button')) {
        const a = call.args.trim();
        const after = code.slice(call.index + call.args.length, call.index + call.args.length + 40);
        const hasTitle = /^"[^"]+"/.test(a) || /^[A-Za-z_.]+\s*\?/.test(a) || /^[A-Za-z]+:\s*"/.test(a);
        const hasLabelClosure = /^\s*\)\s*\{\s*(?:\n|$)/.test(after) || /label\s*:/.test(a) || /^\)\s*\{/.test(after.trim()) || a === '' || /role:/.test(a);
        if (!hasTitle && !hasLabelClosure) problems.push('Button with no title or label: ' + a.slice(0, 40));
    }
    const gate = code.match(/^\s*#if\s+(.+)$/m);
    if (!gate || !/os\(iOS\)/.test(gate[1]) || !/os\(macOS\)/.test(gate[1]) || !/os\(visionOS\)/.test(gate[1]) || /tvOS|watchOS/.test(gate[1])) {
        problems.push('not wrapped in a platform gate for iOS, macOS and visionOS only');
    }
    if (/openURL|UIApplication\.shared\.open|NSWorkspace|SFSafariViewController|ASWebAuthenticationSession|WKWebView|\bLink\(/.test(code)) problems.push('opens the website');
    if (/SecItem|Keychain|TokenStoring/.test(code)) problems.push('touches the Keychain');
    if (/sessionController|signOut|signOutEverywhere|tokenStore|updateBearerToken|UserAuth\b|\.logout\(/.test(code)) problems.push('reaches the sign-in (sessionController / sign-out / token)');
    return problems;
}
for (const [label, code] of [['download', dlCode], ['requests', rqCode]]) {
    const p = judgeScreen(code);
    check('the ' + label + ' screen keeps its promises', p.length === 0, p.join('\n        '));
}

/* ---------- 2: the download screen removes its temporary file on every way out ---------- */
function judgeDownload(code) {
    const problems = [];
    const dAt = code.indexOf('func discard()');
    const discardBody = dAt < 0 ? '' : code.slice(dAt, dAt + 260);
    if (!/AccountExportFile\.remove\(/.test(discardBody)) problems.push('discard() does not call AccountExportFile.remove');
    // discard() is the one way out for a file the screen holds; the only other call removes a file that arrived after the screen went.
    if ((code.match(/AccountExportFile\.remove\(/g) || []).length !== 2) problems.push('AccountExportFile.remove must be reached from discard() and from the late-arrival check only');
    if (!/if hasLeft \|\| Task\.isCancelled\s*\{\s*AccountExportFile\.remove\(result\)/.test(code)) problems.push('a file that arrives after the screen has gone is not removed');
    if (!/exportTask\?\.cancel\(\)/.test(code)) problems.push('leaving the screen does not stop the fetch');
    if (!/\.onDisappear\s*\{[^}]*\bdiscard\(\)[^}]*\}/.test(code)) problems.push('leaving the screen does not discard the file');
    const fAt = code.indexOf('func finish(');
    const fBody = fAt < 0 ? '' : code.slice(fAt, code.indexOf('func ', fAt + 10));
    if (!/discard\(\)/.test(fBody)) problems.push('finish() does not discard the file');
    if (!/completionWithItemsHandler\s*=\s*\{[^}]*onFinish\(completed\)/.test(code)) problems.push('the share sheet does not report finish or cancel');
    if (!/ActivityShareSheet\(fileURL:[^)]*\)\s*\{\s*completed in[\s\S]{0,200}finish\(message:/.test(code)) problems.push('the share finish handler does not call finish(');
    const mac = code.slice(code.indexOf('#if os(macOS)\n        let panel'), code.indexOf('#else\n        isSharing'));
    if (!/NSSavePanel\(\)/.test(mac) || !/copyItem\(at:\s*prepared\.url/.test(mac)) problems.push('the Mac save panel does not copy the prepared file out');
    // The app is sandboxed: only the chosen file is writable, so the temporary copy lives in the system's replacement folder.
    if (!/\.itemReplacementDirectory[^)]*appropriateFor:\s*target/.test(mac) || !/removeItem\(at:\s*folder\)/.test(mac)) problems.push('the Mac save does not use a system replacement folder and remove it');
    if (/deletingLastPathComponent\(\)\.appendingPathComponent/.test(mac)) problems.push('the Mac save writes a temporary file beside the chosen file');
    if ((mac.match(/finish\(message:/g) || []).length < 2) problems.push('the Mac panel does not finish on both success and cancel');
    if (!/\.onAppear\s*\{[^}]*AccountExportFile\.sweepStale\(\)[^}]*\}/.test(code)) problems.push('leftover files are not swept when the screen appears');
    if (/(?:@State|var|let)\s+(?:private\s+)?\w+\s*:\s*Data\??\b/.test(code)) problems.push('the screen stores raw Data');
    if (/accountExport\(|\.accountExport\b/.test(code)) problems.push('the screen calls the API itself instead of prepareAccountExport');
    return problems;
}
check('the download screen removes its temporary file on every way out', judgeDownload(dlCode).length === 0, judgeDownload(dlCode).join('\n        '));

/* ---------- 3: the file core ---------- */
const coreFile = files.find((f) => f.endsWith('IHFeatures/AccountExportFile.swift'));
const coreCode = strip(coreFile, false);
const exportPhp = web('includes/account_export.php');
function judgeCore(code, php) {
    const problems = [];
    const sw = /static let maxBytes\s*=\s*32 \* 1024 \* 1024/.test(code);
    const srv = /const ACCOUNT_EXPORT_MAX_TOTAL_BYTES\s*=\s*32 \* 1024 \* 1024;/.test(php);
    if (!sw) problems.push('the app cap is not 32 MiB');
    if (!srv) problems.push('the server cap is no longer 32 MiB');
    const pAt = code.indexOf('static func prepare(');
    const body = pAt < 0 ? '' : code.slice(pAt);
    const capAt = body.search(/data\.count\s*<=\s*maxBytes/);
    const writeAt = body.search(/data\.write\(to:/);
    if (capAt < 0 || writeAt < 0 || capAt > writeAt) problems.push('the size cap is not checked before the file is written');
    if (!/catch\s*\{[^}]*removeItem\(at:\s*directory\)[^}]*throw AccountExportError\.couldNotWrite/.test(body)) problems.push('a failed write does not remove its folder');
    if (/(?:var|let)\s+\w+\s*:\s*Data\??(?![.\w])/.test(code.replace(/static func prepare[\s\S]*?\{/, ''))) problems.push('a property holds Data');
    if (!/fetch:\s*@Sendable/.test(code)) problems.push('prepare no longer takes the download as a closure');
    return problems;
}
check('the file core enforces the cap, cleans a failed write and holds no Data', judgeCore(coreCode, exportPhp).length === 0, judgeCore(coreCode, exportPhp).join('\n        '));
const appCalls = files.filter((f) => !/(^|\/)IHAPI\//.test(f) && /\baccountExport\(/.test(strip(f, true))).map((f) => path.basename(f));
check('the account export is called from exactly one place in the app', appCalls.length === 1 && appCalls[0] === 'AppRootViewModel+AccountData.swift', appCalls.join(', '));
const vmCode = strip(files.find((f) => f.endsWith('IHFeatures/AppRootViewModel+AccountData.swift')), true);
check('the view model gets the file only through AccountExportFile.prepare', /AccountExportFile\.prepare\(/.test(vmCode) && /client\.accountExport\(\)/.test(vmCode));

/* ---------- 4: the requests screen ---------- */
function judgeRequests(code, vm) {
    const problems = [];
    if (!/rootViewModel\.markSongRequestsSeen\(/.test(code)) problems.push('requests are never marked as seen');
    if (!/loaded\.filter\(\\\.updated\)/.test(code) && !/\.filter\(\\\.updated\)/.test(code)) problems.push('the dot does not come from the server\'s updated flag');
    if (!/request\.canOpenSong/.test(code)) problems.push('Open Song is not tied to canOpenSong');
    if (!/pendingDeepLink\s*=\s*\.song\(/.test(code)) problems.push('Open Song does not use the app\'s deep-link pipeline');
    if (!/SongID\(rawValue:/.test(code)) problems.push('the song id is not parsed');
    if (/URL\(string:|\.url\b|\.status\.rawValue|\.unknown\(let|case \.unknown\(/.test(code)) problems.push('shows or opens something from the server directly');
    if (/Text\(request\.status|Text\("\\\(request\.status/.test(code)) problems.push('shows the raw status');
    if (!/\.isEmpty\s*else\s*\{\s*return nil/.test(code) && !/!raw\.isEmpty/.test(code)) problems.push('an empty song id is not refused');
    if (!/navigationState\s*!=\s*nil/.test(code)) problems.push('Open Song is offered even when the app cannot open songs');
    if (!/try\?\s*await apiClient\.mySongRequestsSeen\(/.test(vm)) problems.push('a failed "seen" call is not dropped');
    if (!/guard !ids\.isEmpty/.test(vm)) problems.push('"seen" is called with no ids (that would mean all)');
    return problems;
}
check('the requests screen follows the website\'s behaviour', judgeRequests(rqCode, vmCode).length === 0, judgeRequests(rqCode, vmCode).join('\n        '));

/* ---------- 5: the account screen ---------- */
const accountFile = files.find((f) => f.endsWith('IHFeatures/AccountView.swift'));
const accountCode = strip(accountFile, false);
function judgeAccount(code) {
    const problems = [];
    for (const n of ['DownloadMyDataView(', 'MyRequestsView(']) {
        const at = code.indexOf(n);
        if (at < 0) { problems.push('account screen does not present ' + n); continue; }
        const before = code.slice(0, at);
        if (before.lastIndexOf('#if os(iOS) || os(macOS) || os(visionOS)') < 0 || before.lastIndexOf('#endif') > before.lastIndexOf('#if os(iOS) || os(macOS) || os(visionOS)')) problems.push(n + ' is outside the iOS/macOS/visionOS gate');
    }
    const open = [...code.matchAll(/isPresenting(DownloadData|MyRequests)\s*=\s*true/g)];
    if (open.length !== 2) problems.push('expected one button for each screen');
    for (const b of open) {
        if (!/offersAccountData/.test(code.slice(Math.max(0, b.index - 600), b.index))) problems.push('a button is not gated on offersAccountData');
    }
    return problems;
}
check('the account screen offers both entries only where platform and server allow', judgeAccount(accountCode).length === 0, judgeAccount(accountCode).join('\n        '));

/* ---------- 6: privacy wording ---------- */
const privacy = web('includes/pages/privacy.php').replace(/<[^>]+>/g, '').replace(/&gt;/g, '>').replace(/\s+/g, ' ').toLowerCase();
const msgFile = files.find((f) => f.endsWith('IHFeatures/AccountDataMessages.swift'));
const messages = strip(msgFile, false).replace(/\s+/g, ' ').toLowerCase();
const PHRASES = ['one file with your account details, favourites, set lists, settings and history', 'never includes passwords, sign-in codes or keys', 'a few times an hour'];
function judgePrivacy(msgs, page) {
    const problems = [];
    for (const phrase of PHRASES) {
        if (!msgs.includes(phrase)) problems.push('the screen no longer says: ' + phrase);
        if (!page.includes(phrase)) problems.push('the privacy page does not say: ' + phrase);
    }
    return problems;
}
check('the download text matches the privacy page', judgePrivacy(messages, privacy).length === 0, judgePrivacy(messages, privacy).join('\n        '));

/* ---------- 7: agreement with the server ---------- */
const reasonSwift = stripSwift(fs.readFileSync(path.join(REPO, 'appApple/Packages/iHymnsKit/Sources/IHAPI/AccountReason.swift'), 'utf8'), { blankStrings: false });
const api = web('api.php');
const reqApi = web('includes/song_request_admin.php');
const modelSwift = stripSwift(fs.readFileSync(path.join(REPO, 'appApple/Packages/iHymnsKit/Sources/IHModels/AccountModels.swift'), 'utf8'), { blankStrings: false });
function judgeServer(php, reason, model, api2, req) {
    const problems = [];
    const swiftWords = [...model.matchAll(/case "(\w+)": self = \./g)].map((m) => m[1]).sort().join(',');
    if (swiftWords !== 'added,declined,pending,reviewed') problems.push('Swift status words are ' + swiftWords);
    if (!/case accountExportUnavailable = "account_export_unavailable"/.test(reason)) problems.push('account_export_unavailable is not a known reason');
    if (!/account_export_unavailable/.test(php) && !/account_export_unavailable/.test(api2)) problems.push('the server no longer sends account_export_unavailable');
    if (!/const ACCOUNT_EXPORT_RATE_PER_HOUR\s*=\s*[2-9]\d*;/.test(php)) problems.push('the export is no longer limited to "a few times an hour"');
    for (const key of ['canOpenSong', 'updated', 'messageToRequester']) {
        if (!new RegExp("'" + key + "'\\s*=>").test(req)) problems.push('the requests answer no longer carries ' + key);
    }
    return problems;
}
check('the app agrees with the server about statuses, reasons and the requests answer', judgeServer(exportPhp, reasonSwift, modelSwift, api, reqApi).length === 0, judgeServer(exportPhp, reasonSwift, modelSwift, api, reqApi).join('\n        '));

/* ---------- 8: self-tests ---------- */
check('self-test: a screen reaching the sign-in is caught', judgeScreen(dlCode + '\nrootViewModel.signOut()').length > 0);
check('self-test: reading the error sentence is caught', judgeScreen(dlCode + '\nerror.localizedDescription').length > 0);
check('self-test: opening the website is caught', judgeScreen(rqCode + '\n@Environment(\\.openURL) var openURL').length > 0);
check('self-test: a Keychain call is caught', judgeScreen(rqCode + '\nlet q = SecItemAdd(x, nil)').length > 0);
check('self-test: adding tvOS to the gate is caught', judgeScreen(mutate(dlCode, /os\(visionOS\)/, 'os(visionOS) || os(tvOS)')).length > 0);
check('self-test: leaving the screen without discarding is caught', judgeDownload(mutate(dlCode, /\.onDisappear\s*\{[^}]*\bdiscard\(\)[^}]*\}/, '.onDisappear { }')).length > 0);
check('self-test: a share sheet that never finishes is caught', judgeDownload(mutate(dlCode, /completionWithItemsHandler\s*=\s*\{[^}]*\}/, 'completionWithItemsHandler = nil')).length > 0);
check('self-test: a finish() that keeps the file is caught', judgeDownload(mutate(dlCode, /func finish\(message: String\) \{\s*discard\(\)/, 'func finish(message: String) {\n        keep()')).length > 0);
check('self-test: a save panel cancel that keeps the file is caught', judgeDownload(mutate(dlCode, /\} else \{\s*finish\(message: AccountDataMessages\.cancelled\)\s*\}\s*#else/, '}\n        #else')).length > 0);
check('self-test: a sibling temporary file is caught', judgeDownload(mutate(dlCode, /let folder = try FileManager\.default\.url\([^\n]*\n/, 'let folder = target.deletingLastPathComponent().appendingPathComponent("x")\n')).length > 0);
check('self-test: a second remove call site is caught', judgeDownload(dlCode + '\nAccountExportFile.remove(prepared)').length > 0);
check('self-test: dropping the sweep is caught', judgeDownload(mutate(dlCode, /\.onAppear\s*\{[^}]*AccountExportFile\.sweepStale\(\)[^}]*\}/, '.onAppear { }')).length > 0);
check('self-test: storing the whole file in the screen is caught', judgeDownload(dlCode + '\n@State private var whole: Data?').length > 0);
check('self-test: the screen calling the API itself is caught', judgeDownload(dlCode + '\ntry await client.accountExport()').length > 0);
check('self-test: a changed app cap is caught', judgeCore(mutate(coreCode, '32 * 1024 * 1024', '64 * 1024 * 1024'), exportPhp).length > 0);
check('self-test: a changed server cap is caught', judgeCore(coreCode, exportPhp.replace('ACCOUNT_EXPORT_MAX_TOTAL_BYTES = 32 * 1024 * 1024', 'ACCOUNT_EXPORT_MAX_TOTAL_BYTES = 64 * 1024 * 1024')).length > 0);
check('self-test: writing before the cap check is caught', judgeCore(mutate(coreCode, /guard data\.count <= maxBytes else \{ throw AccountExportError\.tooLarge \}/, ''), exportPhp).length > 0);
check('self-test: a failed write that leaves its folder is caught', judgeCore(mutate(coreCode, /try\? FileManager\.default\.removeItem\(at: directory\)\n\s*throw AccountExportError\.couldNotWrite/, 'throw AccountExportError.couldNotWrite'), exportPhp).length > 0);
check('self-test: a property holding the whole file is caught', judgeCore(coreCode + '\nstatic var last: Data = Data()', exportPhp).length > 0);
check('self-test: a second API call site is caught', (() => {
    const others = files.filter((f) => !/(^|\/)IHAPI\//.test(f)).map((f) => path.basename(f));
    return others.concat(['X.swift']).length > 0 && /\baccountExport\(/.test('try await apiClient.accountExport()') && appCalls.concat(['X.swift']).length !== 1;
})());
check('self-test: forgetting to mark requests seen is caught', judgeRequests(mutate(rqCode, /rootViewModel\.markSongRequestsSeen\(/, 'rootViewModel.noop('), vmCode).length > 0);
check('self-test: Open Song without canOpenSong is caught', judgeRequests(mutate(rqCode, /request\.canOpenSong/, 'true'), vmCode).length > 0);
check('self-test: opening a song through a URL is caught', judgeRequests(rqCode + '\nlet u = URL(string: "x")', vmCode).length > 0);
check('self-test: seen with no ids (meaning all) is caught', judgeRequests(rqCode, mutate(vmCode, /guard !ids\.isEmpty/, 'guard true')).length > 0);
check('self-test: a "seen" failure that is shown is caught', judgeRequests(rqCode, mutate(vmCode, /try\? await apiClient\.mySongRequestsSeen\(/, 'try await apiClient.mySongRequestsSeen(')).length > 0);
check('self-test: dropping the account-data check is caught', judgeAccount(mutate(accountCode, /rootViewModel\.offersAccountData/g, 'true')).length > 0);
check('self-test: presenting outside the platform gate is caught', judgeAccount(mutate(accountCode, /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/g, '#if true')).length > 0);
check('self-test: a promise the privacy page does not make is caught', judgePrivacy(messages, privacy.replace('a few times an hour', 'whenever you like')).length > 0);
check('self-test: a new status word on one side is caught', judgeServer(exportPhp, reasonSwift, modelSwift.replace('case "declined": self = .declined', 'case "declined": self = .declined\n case "held": self = .held'), api, reqApi).length > 0);
check('self-test: an unknown reason is caught', judgeServer(exportPhp, reasonSwift.replace('account_export_unavailable', 'x'), modelSwift, api, reqApi).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
