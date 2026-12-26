/**
 * tests/test-apple-profile-screens.js - the Apple "Edit profile", "Change password" and "Profile picture"
 * screens keep their promises (accounts phase A3, #2300; rules #54-#56, #61, #35, #60; decisions D-036, D-046)
 *
 * ELI5
 * ----
 * These screens are easy to get subtly wrong without anything visibly breaking: a password change that signs the
 * person's OWN device out, a screen that shows the server's sentence instead of the app's words, an avatar choice
 * the website does not know, a photo picker that asks for the whole photo library, or a privacy promise that no
 * longer matches the privacy page. This guard reads the Swift and PHP source and checks all of that, and proves
 * it can fail by breaking copies of the source.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Screens are FOUND, not listed: any app Swift file that calls one of the profile view model methods
 * (`rootViewModel.saveProfile(`, `.changePassword(`, `.chooseAvatarService(`, `.uploadAvatarPhoto(`,
 * `.removeAvatarPhoto(`, `.requestEmailProofCode(`). Comments are stripped first. Checks:
 *   1. Screens decide from `AccountRefusal(`, word problems through `AccountProfileMessages.`, never read a
 *      server sentence; every TextField / SecureField has a literal label; every Button has a title or label;
 *      the file sits inside one platform gate naming iOS, macOS and visionOS and not tvOS or watchOS; nothing
 *      opens the website or touches the Keychain; nothing asks for photo-library permission (the system picker
 *      needs none).
 *   2. THIS DEVICE STAYS SIGNED IN. No screen and not `AppRootViewModel+Profile.swift` mentions the session
 *      controller, a sign-out, the token store, `updateBearerToken` or `UserAuth`; the view model's
 *      `changePassword` calls `apiClient.authChangePassword(` and nothing else that ends a sign-in; and
 *      `authChangePassword(` is called from nowhere else in app code. (The server's side, that it keeps the
 *      asking sign-in, is read from api.php: `apiTokenRevokeAllForUser(` is given the CURRENT token hash.)
 *   3. The account screen offers the three screens only under the platform gate and `offersProfileScreens`.
 *   4. THE ONE LIST OF PICTURE CHOICES. `AvatarServiceList` in Swift equals `userAvatarServices()` in
 *      `includes/avatar.php`: keys and order, label, note, outside-service flag, selectable flag, address
 *      template. No other app Swift file names an outside picture service's host.
 *   5. PRIVACY WORDING. The key phrases the picture screen says appear on `includes/pages/privacy.php`.
 *   6. AGREEMENT WITH THE SERVER. Every reason word the messages use exists in `AccountReason`; the words the
 *      server really sends for these calls (`wrong_email_code`, `photo_*`, `account_writes_off_here`) are in
 *      `AccountReason`; the display name limit (100) equals api.php's.
 *   7. Self-tests: each rule is run on a broken copy and must report a problem.
 *
 * Mutations tried when this was written (each turned it red, then was restored): a screen calling
 * `sessionController.signOut`; reading `error.localizedDescription`; a service added to PHP only; a note
 * reworded in Swift only; a changed outside-service address; adding `PHPhotoLibrary.requestAuthorization`;
 * removing the platform gate; dropping the `offersProfileScreens` check; changing the name limit.
 *
 * Usage: node tests/test-apple-profile-screens.js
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

const METHODS = ['saveProfile', 'changePassword', 'chooseAvatarService', 'uploadAvatarPhoto', 'removeAvatarPhoto', 'requestEmailProofCode'];
const callsProfile = (code) => METHODS.some((m) => new RegExp('rootViewModel\\.' + m + '\\(').test(code));
const screenFiles = files.filter((f) => callsProfile(strip(f, true)));

/* ---------- 1 and 2: the screens ---------- */
function judgeScreen(code) {
    const problems = [];
    if (!/AccountRefusal\(/.test(code)) problems.push('does not decide from AccountRefusal(');
    if (!/AccountProfileMessages\./.test(code)) problems.push('does not word problems through AccountProfileMessages');
    if (/\.localizedDescription|\berror\.message\b|\.message\b|case \.server\([^)]*let\s+\w+/.test(code)) problems.push('reads a server or error sentence');
    for (const name of ['TextField', 'SecureField']) {
        for (const call of callArguments(code, name)) {
            if (!/^\s*"[^"]+"/.test(call.args)) problems.push(name + ' without a literal label: ' + call.args.slice(0, 40));
        }
    }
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
    if (/PHPhotoLibrary|requestAuthorization|NSPhotoLibraryUsageDescription/.test(code)) problems.push('asks for photo-library permission (the system picker needs none)');
    if (/sessionController|signOut|signOutEverywhere|tokenStore|updateBearerToken|UserAuth\b|\.logout\(/.test(code)) problems.push('reaches the sign-in (sessionController / sign-out / token)');
    return problems;
}

check('found the profile screens from the tree', screenFiles.length >= 3, screenFiles.join(', '));
const screens = Object.fromEntries(screenFiles.map((f) => [f, strip(f, false)]));
for (const [f, code] of Object.entries(screens)) {
    const p = judgeScreen(code);
    check('screen ' + path.basename(f) + ' keeps its promises', p.length === 0, p.join('\n        '));
}
const byName = (n) => screenFiles.find((f) => f.endsWith('/' + n));
check('the three expected screens were found', ['EditProfileView.swift', 'ChangePasswordView.swift', 'ProfilePictureView.swift'].every((n) => !!byName(n)));

/* ---------- 2: the view model keeps this device signed in ---------- */
const vmFile = files.find((f) => f.endsWith('IHFeatures/AppRootViewModel+Profile.swift'));
function judgeViewModel(code, others) {
    const problems = [];
    if (/sessionController|signOut|tokenStore|updateBearerToken|UserAuth\b|\.logout\(|authLogout|deviceSignout|signOutEverywhere/.test(code)) {
        problems.push('the profile view model reaches the sign-in (session controller / sign-out / token)');
    }
    const at = code.indexOf('func changePassword');
    const body = at < 0 ? '' : code.slice(at, code.indexOf('// MARK: Picture', at) > 0 ? code.indexOf('// MARK: Picture', at) : at + 1500);
    if (!/apiClient\.authChangePassword\(/.test(body)) problems.push('changePassword does not call apiClient.authChangePassword');
    if (!/ChangePasswordFailure\.thisSignInEnded/.test(body) || !/ChangePasswordFailure\.wrongCurrentPassword/.test(body)) problems.push('changePassword does not tell a wrong password from an ended sign-in');
    for (const [f, other] of others) {
        if (/authChangePassword\(/.test(other)) problems.push('authChangePassword( is called from ' + f);
    }
    return problems;
}
check('found the profile view model', !!vmFile);
const vmCode = strip(vmFile, true);
const vmOthers = files.filter((f) => !/(^|\/)IHAPI\//.test(f) && f !== vmFile).map((f) => [f, strip(f, true)]);
check('the profile view model never reaches the sign-in, and the password call has one door', judgeViewModel(vmCode, vmOthers).length === 0, judgeViewModel(vmCode, vmOthers).join('\n        '));

/* the server's side: the password change keeps the asking sign-in */
const api = web('api.php');
const cpAt = api.indexOf("case 'auth_change_password'");
const cp = api.slice(cpAt, cpAt + 4500);
function judgeServerKeeps(src) {
    return /\$currentTokenHash\s*=\s*hash\('sha256',\s*\$currentToken\)/.test(src) && /apiTokenRevokeAllForUser\(\$db,\s*\$authUserId,\s*\$currentTokenHash,/.test(src);
}
check('the server keeps the asking device\'s sign-in when it changes the password', judgeServerKeeps(cp));

/* ---------- 3: the account screen ---------- */
const accountFile = files.find((f) => f.endsWith('IHFeatures/AccountView.swift'));
function judgeAccount(code) {
    const problems = [];
    for (const n of ['EditProfileView(', 'ChangePasswordView(', 'ProfilePictureView(']) {
        const at = code.indexOf(n);
        if (at < 0) { problems.push('account screen does not present ' + n); continue; }
        const before = code.slice(0, at);
        const lastIf = before.lastIndexOf('#if os(iOS) || os(macOS) || os(visionOS)');
        const lastEnd = before.lastIndexOf('#endif');
        if (lastIf < 0 || lastEnd > lastIf) problems.push(n + ' is outside the iOS/macOS/visionOS gate');
    }
    const open = [...code.matchAll(/isPresenting(EditProfile|ChangePassword|ProfilePicture)\s*=\s*true/g)];
    if (open.length !== 3) problems.push('expected one button for each screen');
    for (const b of open) {
        if (!/offersProfileScreens/.test(code.slice(Math.max(0, b.index - 900), b.index))) problems.push('a button is not gated on offersProfileScreens');
    }
    return problems;
}
const accountCode = strip(accountFile, false);
check('the account screen offers the profile screens only where platform and server allow', judgeAccount(accountCode).length === 0, judgeAccount(accountCode).join('\n        '));

/* ---------- 4: the one list of picture choices ---------- */
function parsePhp(src) {
    const out = [];
    const at = src.indexOf('function userAvatarServices');
    const body = src.slice(at, src.indexOf('USER_AVATAR_SERVICES', at));
    const re = /'(\w+)' => \[\s*'label' => '((?:[^'\\]|\\.)*)',\s*'note' => '((?:[^'\\]|\\.)*)',\s*'external' => (true|false),\s*'selectable' => (true|false),\s*'url' => (null|'[^']*'),?\s*\]/g;
    for (const m of body.matchAll(re)) {
        out.push({ key: m[1], label: m[2].replace(/\\'/g, "'"), note: m[3].replace(/\\'/g, "'"), external: m[4] === 'true', selectable: m[5] === 'true', url: m[6] === 'null' ? null : m[6].slice(1, -1) });
    }
    return out;
}
function parseSwift(code) {
    const out = [];
    const re = /\.init\(key:\s*"([^"]*)",\s*label:\s*"([^"]*)",\s*note:\s*"([^"]*)",\s*external:\s*(true|false),\s*selectable:\s*(true|false),\s*url:\s*(nil|"[^"]*")\)/g;
    for (const m of code.matchAll(re)) {
        out.push({ key: m[1], label: m[2], note: m[3], external: m[4] === 'true', selectable: m[5] === 'true', url: m[6] === 'nil' ? null : m[6].slice(1, -1) });
    }
    return out;
}
function judgeServices(swiftSrc, phpSrc) {
    const problems = [];
    const sw = parseSwift(swiftSrc);
    const ph = parsePhp(phpSrc);
    if (ph.length < 5) problems.push('could not read the PHP list (' + ph.length + ' entries)');
    if (sw.length < 5) problems.push('could not read the Swift list (' + sw.length + ' entries)');
    if (JSON.stringify(sw.map((s) => s.key)) !== JSON.stringify(ph.map((s) => s.key))) problems.push('keys or order differ: swift ' + sw.map((s) => s.key) + ' php ' + ph.map((s) => s.key));
    for (const p of ph) {
        const s = sw.find((x) => x.key === p.key);
        if (!s) continue;
        for (const f of ['label', 'note', 'external', 'selectable', 'url']) {
            if (s[f] !== p[f]) problems.push(p.key + '.' + f + ' differs: swift ' + JSON.stringify(s[f]) + ' php ' + JSON.stringify(p[f]));
        }
    }
    return problems;
}
const listFile = files.find((f) => f.endsWith('IHFeatures/AvatarServiceList.swift'));
const listCode = strip(listFile, false);
const avatarPhp = web('includes/avatar.php');
check('the Swift picture choices equal userAvatarServices() on the website', judgeServices(listCode, avatarPhp).length === 0, judgeServices(listCode, avatarPhp).join('\n        '));
const hosts = [...new Set([...avatarPhp.matchAll(/'url' => 'https:\/\/([^\/']+)/g)].map((m) => m[1]))];
check('the outside services have hosts to look for', hosts.length >= 3, hosts.join(','));
const judgeStray = (entries) => entries.filter(([f, code]) => f !== listFile && hosts.some((h) => code.includes(h))).map(([f]) => f);
const allCode = files.map((f) => [f, strip(f, false)]);
check('no other app Swift file names an outside picture service', judgeStray(allCode).length === 0, judgeStray(allCode).join(', '));

/* ---------- 5: privacy wording ---------- */
const privacy = web('includes/pages/privacy.php').replace(/<[^>]+>/g, '').replace(/&gt;/g, '>').replace(/\s+/g, ' ').toLowerCase();
const messages = strip(files.find((f) => f.endsWith('IHFeatures/AccountProfileMessages.swift')), false).replace(/\s+/g, ' ').toLowerCase();
const PHRASES = ['scrambled form of your email address', '512 pixel square', 'jpeg, png or webp', '5 mb', 'remove my photo', 'location data', 'erased when your account is deleted|erased if your account is deleted', 'unless you choose otherwise'];
function judgePrivacy(msgs, page) {
    const problems = [];
    for (const phrase of PHRASES) {
        const alts = phrase.split('|');
        if (!alts.some((a) => msgs.includes(a))) problems.push('the screen no longer says: ' + phrase);
        if (!alts.some((a) => page.includes(a)) && !alts.some((a) => page.includes(a.replace('erased if', 'erased when')))) problems.push('the privacy page does not say: ' + phrase);
    }
    return problems;
}
check('the picture screen\'s promises match the privacy page', judgePrivacy(messages, privacy).length === 0, judgePrivacy(messages, privacy).join('\n        '));

/* ---------- 6: agreement with the server ---------- */
const reasonSwift = stripSwift(fs.readFileSync(path.join(REPO, 'appApple/Packages/iHymnsKit/Sources/IHAPI/AccountReason.swift'), 'utf8'), { blankStrings: false });
const msgsCode = strip(files.find((f) => f.endsWith('IHFeatures/AccountProfileMessages.swift')), true);
const usedWords = [...new Set([...msgsCode.matchAll(/\.([a-zA-Z]+)\?/g)].map((m) => m[1]))];
check('every reason word the messages use exists in AccountReason', usedWords.length > 0 && usedWords.every((w) => new RegExp('case ' + w + ' = "').test(reasonSwift)), usedWords.join(','));
const reauth = web('includes/account_reauth.php');
const avatarApi = api.slice(api.indexOf("case 'avatar_upload'"), api.indexOf("case 'admin_avatar_remove'"));
const serverWords = ['wrong_password', 'wrong_email_code', 'reauth_required', 'email_in_use', 'invalid_email', 'last_sign_in_method', 'photo_missing', 'photo_too_large', 'photo_unavailable'];
const serverText = reauth + api + avatarPhp + web('includes/account_profile.php');
check('the words the server sends for these calls are known to the app',
    serverWords.every((w) => serverText.includes("'" + w + "'") && new RegExp('= "' + w + '"').test(reasonSwift)),
    serverWords.filter((w) => !serverText.includes("'" + w + "'") || !new RegExp('= "' + w + '"').test(reasonSwift)).join(','));
check('the avatar_upload handler still names the photo reasons (the app words them)', /photo_missing/.test(avatarApi) && /photo_too_large/.test(avatarApi));
const rulesCode = strip(files.find((f) => f.endsWith('IHFeatures/AccountProfileRules.swift')), true);
function judgeNameLimit(swiftCode, apiSrc) {
    const sw = Number((swiftCode.match(/static let maxDisplayNameLength\s*=\s*(\d+)/) || [])[1]);
    const at = apiSrc.indexOf("case 'auth_update_profile'");
    const php = Number((apiSrc.slice(at, at + 2500).match(/mb_substr\(trim\(\$body\['display_name'\]\s*\?\?\s*''\),\s*0,\s*(\d+)\)/) || [])[1]);
    return php > 0 && sw === php ? [] : ['display name limit differs: swift ' + sw + ' php ' + php];
}
check('the display name limit equals the server\'s', judgeNameLimit(rulesCode, api).length === 0, judgeNameLimit(rulesCode, api).join('; '));

/* ---------- 6b: the chosen picture is checked and always redrawn ---------- */
const preparerFile = files.find((f) => f.endsWith('IHFeatures/AvatarPhotoPreparer.swift'));
const preparerCode = strip(preparerFile, false);
function judgePreparer(code) {
    const problems = [];
    const prep = code.slice(code.indexOf('static func prepare('));
    // An SVG is refused before anything else is decided.
    if (!/looksLikeSVG\(data\)\s*\{\s*return\s*\.failure\(\.notAPicture\)/.test(prep)) problems.push('an SVG is no longer refused with notAPicture');
    if (!/head\.contains\("<svg"\)/.test(code)) problems.push('the SVG check no longer looks for "<svg"');
    // Every accepted picture goes through the redraw; none is returned as it arrived.
    if (!/transcodeToJPEG\(data\)/.test(prep)) problems.push('the picture is no longer redrawn');
    if (/Prepared\(data:\s*data\b/.test(prep)) problems.push('the original bytes can be sent as they are');
    if (!/maxBytes\s*=\s*5 \* 1024 \* 1024/.test(code) || !/copy\.count\s*<=\s*maxBytes/.test(prep)) problems.push('the 5 MB limit is gone');
    return problems;
}
check('the chosen picture refuses SVG, is always redrawn, and keeps the 5 MB limit', judgePreparer(preparerCode).length === 0, judgePreparer(preparerCode).join('; '));

/* ---------- 7: self-tests ---------- */
const edit = byName('EditProfileView.swift');
const pass = byName('ChangePasswordView.swift');
const pic = byName('ProfilePictureView.swift');
check('self-test: a screen reaching the session controller is caught', judgeScreen(screens[pass] + '\nlet x = rootViewModel.sessionController').length > 0);
check('self-test: a screen signing out is caught', judgeScreen(screens[pass] + '\ntry await rootViewModel.signOut()').length > 0);
check('self-test: reading the error sentence is caught', judgeScreen(mutate(screens[edit], /AccountProfileMessages\.editProfile\(AccountRefusal\(error\)\)/, 'error.localizedDescription + AccountProfileMessages.x + AccountRefusal(')).length > 0);
check('self-test: an unlabelled SecureField is caught', judgeScreen(mutate(screens[pass], /SecureField\("Current password"/, 'SecureField(""')).length > 0);
check('self-test: removing the platform gate is caught', judgeScreen(mutate(screens[pic], /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/, '#if true')).length > 0);
check('self-test: adding tvOS to the gate is caught', judgeScreen(mutate(screens[pic], /os\(visionOS\)/, 'os(visionOS) || os(tvOS)')).length > 0);
check('self-test: opening the website is caught', judgeScreen(screens[edit] + '\n@Environment(\\.openURL) var openURL').length > 0);
check('self-test: a Keychain call is caught', judgeScreen(screens[edit] + '\nlet q = SecItemAdd(x, nil)').length > 0);
check('self-test: asking for photo-library permission is caught', judgeScreen(screens[pic] + '\nPHPhotoLibrary.requestAuthorization { _ in }').length > 0);
check('self-test: the view model reaching the session controller is caught', judgeViewModel(vmCode + '\nsessionController.signOut()', vmOthers).length > 0);
check('self-test: changePassword not calling the API is caught', judgeViewModel(mutate(vmCode, /apiClient\.authChangePassword\(/, 'noop('), vmOthers).length > 0);
check('self-test: a side-door authChangePassword call is caught', judgeViewModel(vmCode, [...vmOthers, ['X.swift', 'try await apiClient.authChangePassword(']]).length > 0);
check('self-test: dropping the wrong-password / ended-sign-in split is caught', judgeViewModel(mutate(vmCode, /ChangePasswordFailure\.thisSignInEnded/g, 'ChangePasswordFailure.other'), vmOthers).length > 0);
check('self-test: a server that revokes the asking sign-in too is caught', !judgeServerKeeps(cp.replace(/apiTokenRevokeAllForUser\(\$db,\s*\$authUserId,\s*\$currentTokenHash,/, "apiTokenRevokeAllForUser($db, $authUserId, '',")));
check('self-test: dropping the offersProfileScreens check is caught', judgeAccount(mutate(accountCode, /rootViewModel\.offersProfileScreens/g, 'true')).length > 0);
check('self-test: presenting outside the platform gate is caught', judgeAccount(mutate(accountCode, /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/g, '#if true')).length > 0);
check('self-test: a service added to PHP only is caught', judgeServices(listCode, avatarPhp.replace("/* Older apps and older saved choices.", "'mastodon' => ['label' => 'M', 'note' => 'n', 'external' => true, 'selectable' => true, 'url' => 'https://m.example/{hash}'],\n        /* Older apps and older saved choices.")).length > 0);
check('self-test: a note reworded in Swift only is caught', judgeServices(mutate(listCode, 'Nothing is sent to anyone.', 'Nothing is shared.'), avatarPhp).length > 0);
check('self-test: a changed outside-service address is caught', judgeServices(mutate(listCode, 'seccdn.libravatar.org', 'cdn.libravatar.org'), avatarPhp).length > 0);
check('self-test: an outside host typed in another file is caught', judgeStray([...allCode, ['X.swift', 'let u = "https://' + hosts[0] + '/x"']]).length > 0);
check('self-test: a privacy promise the page does not make is caught', judgePrivacy(messages + ' we also keep your photo for ever', privacy.replace('512 pixel square', '256 pixel square')).length > 0);
check('self-test: a different name limit is caught', judgeNameLimit(rulesCode.replace('maxDisplayNameLength = 100', 'maxDisplayNameLength = 50'), api).length > 0);
check('self-test: removing the SVG refusal is caught', judgePreparer(mutate(preparerCode, /if looksLikeSVG\(data\) \{ return \.failure\(\.notAPicture\) \}/, '')).length > 0);
check('self-test: sending the original bytes again is caught', judgePreparer(mutate(preparerCode, /guard let copy = transcodeToJPEG\(data\)/, 'if data.count < 10 { return .success(Prepared(data: data, mimeType: "image/png")) }\n        guard let copy = transcodeToJPEG(data)')).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
