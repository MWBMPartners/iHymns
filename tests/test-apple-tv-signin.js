/**
 * tests/test-apple-tv-signin.js - the rules the Apple TV "sign in with a code" feature must never break
 * (S1, issue #2333, plan docs/plans/apple-tv-programme.md section S1)
 *
 * ELI5
 * ----
 * The TV signs in by showing a code and a QR picture. Five things must stay true or the feature turns
 * unsafe without anything looking wrong:
 *   1. The TV never makes the automatic sign-in key (that key is for phones and Macs; a TV in a hall is
 *      shared), and never touches the older apps' shared sign-in item.
 *   2. The long secret code the TV polls with is never written to a log or shown.
 *   3. The web address on screen is the one the SERVER sent, never one typed into the app.
 *   4. The new sign-in goes through the app's ONE sign-in path (SessionController), and the app judges a
 *      "not yet" answer by status plus the machine reason word, with words the server really sends.
 *   5. Signing in or out, or a change of what the reader may see, tells the rest of the app to empty
 *      what it shows (projected song, prepared songs, Home, Top Shelf).
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Files are found by walking the tree (non-test Swift), comments removed first. The device-code feature's
 * own files are FOUND by their content (anything that mentions the device-code endpoints or model), not
 * from a typed list. The reason words are read from `api.php`'s poll case. Each check is a pure function,
 * and the self-tests at the end run each one on a deliberately broken copy and require it to fail.
 *
 * Mutations tried when this was written (each turned it red, then was restored): `enrolKeyStore` in
 * the sign-in model; `IHLog.auth.info("\(deviceCode)")`; a typed "ihymns.app/link" in the sign-in view;
 * `tokenStore.save` in the completion; renaming `authorization_pending` in Swift; removing a
 * `ContentScopeReset.post` from `clearContentScopeAtSignOut`.
 *
 * Usage: node tests/test-apple-tv-signin.js
 */
import { appSwiftFiles, read, stripSwift, selfTest, braceBlock, REPO } from './lib/swift-source.js';
import fs from 'node:fs';
import path from 'node:path';

selfTest();

let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.slice(0, 5).join('\n        '));
}

// ---- the feature's files, FOUND from the tree -------------------------------------------------------------
const FEATURE_MARKERS = /authDeviceCode(Request|Poll)|DeviceCodeSignInModel|DeviceCodeGrant|LiveDeviceCodeService|TVSignInView/;
const files = appSwiftFiles().map((f) => ({ file: f, code: stripSwift(read(f)) }));
const feature = files.filter((f) => FEATURE_MARKERS.test(f.code));
const swiftOf = (re) => files.filter((f) => re.test(f.file));

// ---- 1. no key, no shared item ------------------------------------------------------------------------------
function noKeyOrSharedItem(list) {
    const bad = [];
    for (const { file, code } of list) {
        if (/\b[eE]nrolKey|enrol-key|app\.ihymns\.token|LegacySharedTokenReader|synchronizable\s*:\s*true|KeychainTokenStore\s*\(/.test(code)) {
            bad.push(file + ' touches the enrol key, the shared sign-in item or builds a Keychain store');
        }
    }
    return bad;
}
function tvOSBuildsNoKey() {
    const storage = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHAuth/AuthStorage.swift'));
    const m = storage.match(/#if os\(tvOS\)[^\n]*\n([\s\S]*?)#else/);
    return m && /enrolKey[^\n]*=\s*nil/.test(m[1]) ? [] : ['AuthStorage.live() no longer sets the enrol key to nil on tvOS'];
}

// ---- 2. the device code is never logged or shown -----------------------------------------------------------
function neverLogged(list) {
    const bad = [];
    for (const { file, code } of list) {
        for (const line of code.split('\n')) {
            if (/(IHLog\.|logger\.|Logger\(|os_log|NSLog|print\(|debugPrint|dump\()/.test(line) && /deviceCode|userCode|verificationUri/.test(line)) {
                bad.push(file + ': ' + line.trim());
            }
        }
        // The long secret is only ever a local variable or a parameter: never a stored property.
        if (/\b(var|let)\s+deviceCode\b/.test(code) && /DeviceCodeSignInModel/.test(code) && /@ObservationIgnored\s+private\s+(var|let)\s+deviceCode/.test(code)) {
            bad.push(file + ' stores the device code as a property of the model');
        }
    }
    const grant = files.find((f) => /struct DeviceCodeGrant/.test(f.code));
    if (!grant || !/CustomStringConvertible/.test(grant.code) || !/DeviceCodeGrant\(redacted\)/.test(grant.code)) {
        bad.push('DeviceCodeGrant must print as "redacted"');
    }
    const view = files.filter((f) => /(^|\/)TV(SignIn|Account)View\.swift$/.test(f.file));
    for (const { file, code } of view) if (/\.deviceCode\b|grant\.deviceCode/.test(code)) bad.push(file + ' reaches the long device code');
    return bad;
}

// ---- 3. the address is the server's ------------------------------------------------------------------------
function addressFromServer(list, modelCode) {
    const bad = [];
    for (const { file, code } of list) {
        if (!/(^|\/)(TVSignInView|TVAccountView|TVSignInText|DeviceCodeSignInModel)\.swift$/.test(file)) continue;
        if (/URL\(string:|"https?:\/\/|"[^"\n]*ihymns\.app|"[^"\n]*\/link\b/.test(code)) bad.push(file + ' contains a typed web address');
    }
    if (!/verificationUri/.test(modelCode)) bad.push('the model no longer uses the server\'s verification address');
    return bad;
}

// ---- 4. one sign-in path; status + reason words from the server -------------------------------------------
function oneSignInPath(list) {
    const bad = [];
    for (const { file, code } of list) {
        if (/DeviceCodeSignInModel\.swift$|TV(SignIn|Account)View\.swift$|LiveDeviceCodeService\.swift$/.test(file) &&
            /tokenStore|updateBearerToken|\.save\(|setSignedOutHere/.test(code) && !/extension SessionController/.test(code)) {
            bad.push(file + ' stores a token or changes sign-in state itself');
        }
    }
    const glue = list.find((f) => /AppRootViewModel\+DeviceCodeSignIn\.swift$/.test(f.file));
    if (!glue || !/sessionController\.signIn\(session:/.test(glue.code)) bad.push('the completion no longer calls sessionController.signIn(session:)');
    const callers = files.filter((f) => /apiClient\.authDeviceCodePoll\(/.test(f.code)).map((f) => f.file);
    if (callers.length !== 1 || !/LiveDeviceCodeService\.swift$/.test(callers[0])) bad.push('authDeviceCodePoll must be called only by LiveDeviceCodeService, found: ' + callers.join(', '));
    return bad;
}
function reasonWords(swiftEnumCode, phpApi) {
    const bad = [];
    const at = swiftEnumCode.search(/enum\s+DeviceCodePollRefusal/);
    const open = at < 0 ? -1 : swiftEnumCode.indexOf('{', at);
    const blk = open < 0 ? null : braceBlock(swiftEnumCode, open);
    const enumText = blk ? (typeof blk === 'string' ? blk : blk.text) : '';
    const swiftWords = [...enumText.matchAll(/case\s+\w+\s*=\s*"([a-z_]+)"/g)].map((m) => m[1]);
    const a = phpApi.indexOf("case 'auth_device_code_poll'");
    const b = phpApi.indexOf("case 'auth_device_code_link_lookup'");
    const poll = phpApi.slice(a, b);
    const phpWords = new Set([...poll.matchAll(/sendJson\(\['error' => '[a-z_]+', 'reason' => '([a-z_]+)'\], 400\)/g)].map((m) => m[1]));
    if (swiftWords.length < 5) bad.push('could not read the Swift reason words');
    for (const w of swiftWords) if (!phpWords.has(w)) bad.push(`Swift word "${w}" is not a reason api.php sends from the poll`);
    for (const w of phpWords) if (!swiftWords.includes(w)) bad.push(`api.php sends reason "${w}" that the app does not know`);
    return bad;
}
function noSentenceMatching(list) {
    const bad = [];
    for (const { file, code } of list) {
        if (!/DeviceCodeSignInModel\.swift$/.test(file)) continue;
        if (/message\s*==\s*"|\.contains\("|localizedDescription/.test(code)) bad.push(file + ' judges an error by its sentence');
    }
    return bad;
}

// ---- 5. every clearing step is reached on scope change -----------------------------------------------------
function resetPosted(scopeCode) {
    const bad = [];
    // #2607: a changed answer is handled by `applyContentScope`, which must reach the clearing that posts.
    if (!/func applyContentScope\b[\s\S]*?await clearContentScopedLocalData\(\)/.test(scopeCode)) bad.push('applyContentScope does not reach the clearing that posts the reset');
    for (const fn of ['clearContentScopeAtSignOut', 'clearContentScopedLocalData']) {
        const at = scopeCode.search(new RegExp('func\\s+' + fn + '\\b'));
        const open = at < 0 ? -1 : scopeCode.indexOf('{', scopeCode.indexOf(')', at));
        const body = open < 0 ? null : braceBlock(scopeCode, open);
        const text = body ? (typeof body === 'string' ? body : body.text) : '';
        if (!/ContentScopeReset\.post\(/.test(text)) bad.push(fn + ' does not post the content-scope reset notification');
    }
    return bad;
}

// ---- 6. Settings gets exactly one row -------------------------------------------------------------------------
function oneSettingsRow(settingsCode) {
    const n = (settingsCode.match(/TVAccountView\(/g) || []).length;
    return n === 1 ? [] : [`TVSettingsRemoteView must reference TVAccountView exactly once, found ${n}`];
}

// ---- 7. the projection listens for the reset, and the refusal notice has a Sign in button (S1b) -------------
function projectionListens(list) {
    const bad = [];
    const mine = list.filter((f) => /class ProjectionViewModel\b|extension ProjectionViewModel\b/.test(f.code));
    if (!mine.some((f) => /ihContentScopeDidReset/.test(f.code) && /(addObserver|notifications\(named)/.test(f.code))) {
        bad.push('ProjectionViewModel never listens for ihContentScopeDidReset');
    }
    if (!mine.some((f) => /handleScopeReset/.test(f.code) && /signedIn/.test(f.code))) bad.push('the projection does not retry a blocked song after signedIn');
    const scene = list.filter((f) => /struct ProjectionSceneView\b/.test(f.code));
    if (!scene.some((f) => /ihTVSignInRequested/.test(f.code) && /accessibilityLabel\("Sign in"\)/.test(f.code))) {
        bad.push('ProjectionSceneView has no labelled Sign in button that posts ihTVSignInRequested');
    }
    return bad;
}

// ---- run on the real tree ------------------------------------------------------------------------------------
const enumFile = files.find((f) => /enum DeviceCodePollRefusal/.test(f.code));
const apiPhp = fs.readFileSync(path.join(REPO, 'appWeb/public_html/api.php'), 'utf8');
const scopeCode = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/AppRootViewModel+ContentScope.swift'));
const settingsCode = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/TVSettingsRemoteView.swift'));
const modelCode = (files.find((f) => /DeviceCodeSignInModel\.swift$/.test(f.file)) || { code: '' }).code;

check('the feature files were found (not an empty list)', feature.length >= 6 ? [] : ['found only ' + feature.length + ' feature files']);
check('1. the TV feature never touches the enrol key or the shared sign-in item', noKeyOrSharedItem(feature));
check('1. tvOS builds no enrol key store', tvOSBuildsNoKey());
check('2. the device code is never logged, stored or shown', neverLogged(feature));
check('3. the web address comes from the server, never typed', addressFromServer(feature, modelCode));
check('4. the token goes only through SessionController', oneSignInPath(feature));
check('4. reason words match what api.php sends', enumFile ? reasonWords(enumFile.code, apiPhp) : ['DeviceCodePollRefusal not found']);
check('4. an error is never judged by its sentence', noSentenceMatching(feature));
check('5. every clearing step posts the reset notification', resetPosted(scopeCode));
check('7. the projection listens for the reset and offers Sign in', projectionListens(files));
check('6. Settings has exactly one Account row', oneSettingsRow(settingsCode));
const listeners = files.filter((f) => /ihContentScopeDidReset/.test(f.code) && /(addObserver|notifications\(named)/.test(f.code));
console.log('  NOTE  listeners of the reset notification found in the tree: ' + (listeners.map((l) => l.file).join(', ') || 'NONE YET (Lane A / Lane C must add them)'));

// ---- self-tests: each rule must fail on a broken copy -----------------------------------------------------------
function expectBad(name, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + name + ' did not notice the break'); } else console.log('  PASS  self-test: ' + name);
}
expectBad('enrol key in the feature', noKeyOrSharedItem([{ file: 'X.swift', code: 'let k = enrolKeyStore' }]));
expectBad('shared item in the feature', noKeyOrSharedItem([{ file: 'X.swift', code: 'LegacySharedTokenReader()' }]));
expectBad('device code logged', neverLogged([{ file: 'X.swift', code: 'IHLog.auth.info("\\(deviceCode)")' }]));
expectBad('typed web address', addressFromServer([{ file: 'TVSignInView.swift', code: 'Text("ihymns.app/link")' }], 'verificationUri'));
expectBad('token saved in the view', oneSignInPath([{ file: 'TVSignInView.swift', code: 'try await tokenStore.save(t)' }]));
expectBad('reason word renamed', reasonWords('case a = "authorization_pendin"\ncase b = "slow_down"\ncase c = "access_denied"\ncase d = "expired_token"\ncase e = "invalid_request"', apiPhp));
expectBad('sentence matching', noSentenceMatching([{ file: 'DeviceCodeSignInModel.swift', code: 'if message == "slow down" {}' }]));
expectBad('post removed from sign-out', resetPosted(scopeCode.replace(/ContentScopeReset\.post\(\.signedOut[^)]*\)/, '')));
expectBad('projection listener removed', projectionListens(files.map((f) => ({ file: f.file, code: f.code.replace(/ihContentScopeDidReset/g, 'x') }))));
expectBad('two settings rows', oneSettingsRow('TVAccountView(a) TVAccountView(b)'));

console.log(failures === 0 ? '\nPASS' : `\n${failures} FAILED`);
process.exit(failures === 0 ? 0 : 1);
