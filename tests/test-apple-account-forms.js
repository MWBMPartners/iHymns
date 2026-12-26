/**
 * tests/test-apple-account-forms.js - the Apple "Create account" and "Forgot password" screens keep their
 * promises (accounts phase A2, #2300; rules #54-#56, #35, #60; decision D-036)
 *
 * ELI5
 * ----
 * These two screens are easy to get subtly wrong without anything visibly breaking: showing the server's own
 * sentence instead of the app's words, signing a device in by a side door so it never gets its own sign-in,
 * opening the website inside the app, or showing a typing screen on the Apple TV or Watch. This guard reads
 * the Swift source and checks the promises, and proves it can fail by breaking copies of the source.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Screen files are FOUND, not listed: any app Swift file that calls `rootViewModel.register(` or
 * `rootViewModel.requestPasswordResetLink(`. Comments are stripped first. Checks:
 *   1. Screens decide from `AccountRefusal(` and word the problem through `AccountFormMessages.`; they never
 *      read the server's sentence (`.message`, `localizedDescription`, `case .server(` binding a message).
 *   2. Every `TextField(` / `SecureField(` has a non-empty literal label; every `Button(` has a title or a
 *      `label:` closure (icon-only buttons are the other guard's job, test-apple-icon-button-labels.js).
 *   3. The whole screen is inside a platform gate that names iOS, macOS and visionOS and not tvOS or watchOS,
 *      and the login screen presents the screens only under that gate AND `offersAccountScreens`.
 *   4. No website is opened and no Keychain call is made from a screen (D-036, rule #60).
 *   5. Joining signs in through the ONE session controller: the view model calls `sessionController.register(`;
 *      the controller's `register` hands the token to `signIn(token:` and never saves a token itself; and
 *      `authRegister(` is called from nowhere else in app code except that controller method and the API layer.
 *   6. Agreement with the server, read from the tree: the reason words the messages test exist in
 *      `AccountReason`, `email_required` is the word `includes/account_signup.php` sends, the password
 *      limits (8, 128) and username minimum (3) equal those in api.php's `auth_register`, and the two
 *      captcha form keys exist in `captchaFormKeys()`.
 *   7. Self-tests: each rule is run on a broken copy and must report a problem.
 *
 * Mutations tried when this was written (each turned it red, then was restored): reading `error.message` in
 * a screen; calling `apiClient.authRegister(` from the view model; removing the platform gate; adding an
 * `openURL`; dropping the `offersAccountScreens` check; changing a password limit; removing a TextField label.
 *
 * Usage: node tests/test-apple-account-forms.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { appSwiftFiles, read, stripSwift, callArguments, REPO, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 700) : ''));
}

const web = (p) => fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', p), 'utf8');
const files = appSwiftFiles();
const strip = (rel, blank = false) => stripSwift(read(rel), { blankStrings: blank });

/** Screens: any app file that calls the two view model methods. */
const screenFiles = files.filter((f) => /rootViewModel\.(register|requestPasswordResetLink)\(/.test(strip(f, true)));

function judgeScreen(code) {
    const problems = [];
    if (!/AccountRefusal\(/.test(code)) problems.push('does not decide from AccountRefusal(');
    if (!/AccountFormMessages\./.test(code)) problems.push('does not word problems through AccountFormMessages');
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
    return problems;
}

check('found the account screens from the tree', screenFiles.length >= 2, screenFiles.join(', '));
const screens = Object.fromEntries(screenFiles.map((f) => [f, strip(f, false)]));
for (const [f, code] of Object.entries(screens)) {
    const p = judgeScreen(code);
    check('screen ' + path.basename(f) + ' keeps its promises', p.length === 0, p.join('\n        '));
}

/* 3b. login screen presents them only under the gate and offersAccountScreens */
const loginFile = files.find((f) => f.endsWith('IHFeatures/LoginView.swift'));
function judgeLogin(code) {
    const problems = [];
    const uses = ['CreateAccountView(', 'ForgotPasswordView('].filter((n) => code.includes(n));
    if (uses.length !== 2) problems.push('login screen does not present both screens');
    for (const n of uses) {
        const at = code.indexOf(n);
        const before = code.slice(0, at);
        const lastIf = before.lastIndexOf('#if os(iOS) || os(macOS) || os(visionOS)');
        const lastEnd = before.lastIndexOf('#endif');
        if (lastIf < 0 || lastEnd > lastIf) problems.push(n + ' is outside the iOS/macOS/visionOS gate');
    }
    const buttons = [...code.matchAll(/isPresenting(CreateAccount|ForgotPassword)\s*=\s*true/g)];
    if (buttons.length !== 2) problems.push('expected one button for each screen');
    for (const b of buttons) {
        if (!/offersAccountScreens/.test(code.slice(Math.max(0, b.index - 300), b.index))) problems.push('a button is not gated on offersAccountScreens');
    }
    return problems;
}
const loginCode = strip(loginFile, false);
check('the login screen offers the screens only where the platform and server allow', judgeLogin(loginCode).length === 0, judgeLogin(loginCode).join('\n        '));

/* 5. one session controller */
const vmFile = files.find((f) => f.endsWith('IHFeatures/AppRootViewModel+Register.swift'));
const ctlFile = files.find((f) => f.endsWith('IHAuth/SessionController+Register.swift'));
check('found the view model and controller register extensions', !!vmFile && !!ctlFile);
function judgeFlow(vm, ctl, others) {
    const problems = [];
    if (!/sessionController\.register\(/.test(vm)) problems.push('the view model does not join through sessionController.register');
    if (/apiClient\.authRegister\(/.test(vm)) problems.push('the view model calls authRegister directly');
    const body = ctl.slice(ctl.indexOf('func register'));
    if (!/\bsignIn\(token:/.test(body)) problems.push('the controller does not hand the token to signIn(token:');
    if (/tokenStore\.save|\.updateBearerToken/.test(body)) problems.push('the controller saves the token itself');
    if (!/currentDeviceDetails\(\)/.test(body) || !/device:\s*device/.test(body)) problems.push('the controller does not send this install\'s device details');
    for (const [f, code] of others) {
        if (/authRegister\(/.test(code)) problems.push('authRegister( is called from ' + f);
    }
    return problems;
}
const vmCode = strip(vmFile, true);
const ctlCode = strip(ctlFile, true);
const others = files
    .filter((f) => !/(^|\/)(IHAPI)\//.test(f) && f !== vmFile && f !== ctlFile)
    .map((f) => [f, strip(f, true)]);
check('joining goes through the one session controller', judgeFlow(vmCode, ctlCode, others).length === 0, judgeFlow(vmCode, ctlCode, others).join('\n        '));

/* 6. agreement with the server */
const api = web('api.php');
const regAt = api.indexOf("case 'auth_register'");
const reg = api.slice(regAt, regAt + 9000);
const phpNums = {
    usernameMin: Number((reg.match(/strlen\(\$username\)\s*<\s*(\d+)/) || [])[1]),
    passwordMin: Number((reg.match(/strlen\(\$password\)\s*<\s*(\d+)/) || [])[1]),
    passwordMax: Number((reg.match(/strlen\(\$password\)\s*>\s*(\d+)/) || [])[1]),
};
const rules = strip(files.find((f) => f.endsWith('IHFeatures/AccountFormRules.swift')), true);
const swiftNum = (n) => Number((rules.match(new RegExp('static let ' + n + '\\s*=\\s*(\\d+)')) || [])[1]);
function judgeAgreement(rulesCode, php) {
    const problems = [];
    const sw = (n) => Number((rulesCode.match(new RegExp('static let ' + n + '\\s*=\\s*(\\d+)')) || [])[1]);
    if (!(php.usernameMin > 0) || sw('minUsernameLength') !== php.usernameMin) problems.push('username minimum differs: swift ' + sw('minUsernameLength') + ' php ' + php.usernameMin);
    if (!(php.passwordMin > 0) || sw('minPasswordLength') !== php.passwordMin) problems.push('password minimum differs');
    if (!(php.passwordMax > 0) || sw('maxPasswordLength') !== php.passwordMax) problems.push('password maximum differs');
    return problems;
}
check('the on-device rules equal the server\'s', judgeAgreement(rules, phpNums).length === 0, judgeAgreement(rules, phpNums).join('; '));

const reasonSwift = stripSwift(fs.readFileSync(path.join(REPO, 'appApple/Packages/iHymnsKit/Sources/IHAPI/AccountReason.swift'), 'utf8'), { blankStrings: false });
const msgs = strip(files.find((f) => f.endsWith('IHFeatures/AccountFormMessages.swift')), true);
const usedWords = [...new Set([...msgs.matchAll(/\.([a-zA-Z]+)\?/g)].map((m) => m[1]))];
check('the reason words the messages use exist in AccountReason', usedWords.length > 0 && usedWords.every((w) => new RegExp('case ' + w + ' = "').test(reasonSwift)), usedWords.join(','));
const signup = web('includes/account_signup.php');
check('email_required is the word the server sends', /ACCOUNT_SIGNUP_REASON_EMAIL_REQUIRED\s*=\s*'email_required'/.test(signup) && /case emailRequired = "email_required"/.test(reasonSwift));
const captchaPhp = web('includes/captcha.php');
const keys = fs.readFileSync(path.join(REPO, 'appApple/Packages/iHymnsKit/Sources/IHModels/AppStatus.swift'), 'utf8');
const formKeys = captchaPhp.slice(captchaPhp.indexOf('function captchaFormKeys'), captchaPhp.indexOf('function captchaFormKeys') + 600);
check('the two captcha form keys exist on the server',
    /registrationFormKey = "registration"/.test(keys) && /'registration'/.test(formKeys) && /passwordResetFormKey = "password_reset"/.test(keys) && /'password_reset'/.test(formKeys));

/* ---- self-tests ---- */
const mutate = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };
const create = screenFiles.find((f) => f.endsWith('CreateAccountView.swift'));
const forgot = screenFiles.find((f) => f.endsWith('ForgotPasswordView.swift'));
check('found the two screens by name too', !!create && !!forgot);
check('self-test: reading the error sentence is caught', judgeScreen(mutate(screens[create], /AccountFormMessages\.createAccount\(AccountRefusal\(error\)\)/, 'error.localizedDescription + AccountFormMessages.x + AccountRefusal(')).length > 0);
check('self-test: an unlabelled TextField is caught', judgeScreen(mutate(screens[create], /TextField\("Username"/, 'TextField(""')).length > 0);
check('self-test: removing the platform gate is caught', judgeScreen(mutate(screens[forgot], /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/, '#if true')).length > 0);
check('self-test: adding tvOS to the gate is caught', judgeScreen(mutate(screens[forgot], /os\(visionOS\)/, 'os(visionOS) || os(tvOS)')).length > 0);
check('self-test: opening the website is caught', judgeScreen(screens[forgot] + '\n@Environment(\\.openURL) var openURL').length > 0);
check('self-test: a Keychain call is caught', judgeScreen(screens[forgot] + '\nlet q = SecItemAdd(x, nil)').length > 0);
check('self-test: dropping the offersAccountScreens gate is caught', judgeLogin(mutate(loginCode, /if rootViewModel\.offersAccountScreens \{/, 'if true {')).length > 0);
check('self-test: presenting outside the platform gate is caught', judgeLogin(mutate(loginCode, /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/g, '#if true')).length > 0);
check('self-test: the view model calling authRegister directly is caught', judgeFlow(mutate(vmCode, /sessionController\.register\(/, 'apiClient.authRegister('), ctlCode, others).length > 0);
check('self-test: the controller saving the token itself is caught', judgeFlow(vmCode, mutate(ctlCode, /try await signIn\(token:/, 'try await tokenStore.save(session.token); try await signIn(token:'), others).length > 0);
check('self-test: a side-door authRegister call is caught', judgeFlow(vmCode, ctlCode, [...others, ['X.swift', 'try await apiClient.authRegister(']]).length > 0);
check('self-test: a different password limit is caught', judgeAgreement(mutate(rules, /maxPasswordLength = 128/, 'maxPasswordLength = 64'), phpNums).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
