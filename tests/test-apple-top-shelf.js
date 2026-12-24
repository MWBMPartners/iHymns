/**
 * test-apple-top-shelf.js - the Apple TV Top Shelf banner stays small, private and cleared (#2344, D-045, rule #57)
 *
 * ELI5: the banner is seen by the whole room. So (1) the banner extension must not be able to sign in, read the
 * Keychain or use the network; (2) the app writes its note only for the public-domain reader, never from account
 * history; (3) every sign-out and every change of "who may see what" empties the note BEFORE it completes; (4) the
 * project is wired so the extension is built, embedded, and shares one App Group id and one link scheme everywhere.
 *
 * Swift cannot be compiled here (the real build is `xcodebuild -scheme iHymnsTV`), so this reads the source. Every file
 * is found by walking the tree, comments are stripped first (rule #34), and `selfTest()` below breaks each rule in a
 * copy of the source and requires the check to go red (mutation-proof).
 *
 * MUTATIONS RUN BY selfTest(): add `import IHAPI` to the extension; add `URLSession` to it; add a dependency to the
 * IHTopShelf target; remove the scope guard from the writer; use account history in the writer; remove the clear from
 * `post`, from sign-out, from sign-out-everywhere, from the `.clear` branch and from `clearContentScopeAtSignOut`;
 * change the group id in one entitlements file; drop the extension from the TV's embed phase; change the link scheme.
 */
import fs from 'node:fs';
import path from 'node:path';
import { REPO, APPLE, KIT_SOURCES, read, stripSwift, braceBlock, selfTest as helperSelfTest } from './lib/swift-source.js';

const walk = (dir, pred, out = []) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        if (['.build', 'DerivedData', 'node_modules'].includes(e.name)) continue;
        const full = path.join(dir, e.name);
        if (e.isDirectory()) walk(full, pred, out); else if (pred(full)) out.push(path.relative(REPO, full));
    }
    return out;
};

/** The text of `func <name>` (first match), from its signature to its closing brace, in stripped code. */
function funcBody(code, name) {
    const m = new RegExp('func\\s+' + name + '\\b[^{]*\\{').exec(code);
    if (!m) return null;
    return braceBlock(code, m.index + m[0].length - 1)?.text ?? null;
}
const imports = (code) => [...code.matchAll(/^\s*(?:@\w+\s+)*import\s+(\w+)/gm)].map((m) => m[1]);

function gather() {
    const files = new Map();
    const add = (rel) => files.set(rel, read(rel));
    walk(path.join(APPLE, 'Apps', 'iHymnsTopShelf'), () => true).forEach(add);
    walk(path.join(KIT_SOURCES, 'IHTopShelf'), () => true).forEach(add);
    walk(path.join(KIT_SOURCES, 'IHFeatures'), (f) => f.endsWith('.swift')).forEach(add);
    walk(path.join(KIT_SOURCES, 'IHAppSupport'), (f) => f.endsWith('.swift')).forEach(add);
    for (const rel of ['appApple/Packages/iHymnsKit/Package.swift', 'appApple/iHymns.xcodeproj/project.pbxproj',
        'appApple/Apps/iHymnsTV/Info.plist', 'appApple/Apps/iHymnsTV/iHymnsTV.entitlements']) add(rel);
    return files;
}

/** Returns the list of failed rule names for a set of files (an empty list is a pass). */
function check(files) {
    const bad = [];
    const rule = (ok, name) => { if (!ok) bad.push(name); };
    const swift = (rel) => stripSwift(files.get(rel) ?? '', { blankStrings: false });
    const under = (prefix, ext = '.swift') => [...files.keys()].filter((f) => f.includes(prefix) && f.endsWith(ext));

    // 1. The extension and its note module reach nothing but Foundation and TVServices.
    const extFiles = under('Apps/iHymnsTopShelf/Sources/');
    rule(extFiles.length > 0, 'extension source found');
    for (const f of extFiles) {
        const code = swift(f);
        rule(imports(code).every((i) => ['IHTopShelf', 'TVServices', 'Foundation'].includes(i)), `${f}: extension imports only IHTopShelf/TVServices`);
        rule(!/\b(URLSession|URLRequest|SecItem|SecKey|Keychain|NWConnection|NWBrowser)\b/.test(code), `${f}: extension has no network or Keychain`);
    }
    const moduleFiles = under('Sources/IHTopShelf/');
    rule(moduleFiles.length > 0, 'IHTopShelf source found');
    for (const f of moduleFiles) {
        const code = swift(f);
        rule(imports(code).every((i) => i === 'Foundation'), `${f}: IHTopShelf imports Foundation only`);
        rule(!/\b(URLSession|SecItem|Keychain)\b/.test(code), `${f}: IHTopShelf has no network or Keychain`);
    }
    const pkg = swift('appApple/Packages/iHymnsKit/Package.swift');
    const tgt = /\.target\(name: "IHTopShelf"([^)]*)\)/.exec(pkg);
    rule(!!tgt && !/dependencies:/.test(tgt[1]), 'IHTopShelf target has no dependencies');
    const pbx = files.get('appApple/iHymns.xcodeproj/project.pbxproj') ?? '';
    const extTarget = /\/\* iHymnsTopShelf \*\/ = \{\s*isa = PBXNativeTarget;[\s\S]*?packageProductDependencies = \(([^)]*)\)/.exec(pbx);
    rule(!!extTarget, 'extension target exists');
    rule(!!extTarget && [...extTarget[1].matchAll(/\/\* (\w+) \*\//g)].every((m) => m[1] === 'IHTopShelf'), 'extension target links only IHTopShelf');

    // 2. The writer: public-domain scope only, never account history.
    const publisher = swift('appApple/Packages/iHymnsKit/Sources/IHFeatures/TopShelfPublisher.swift');
    const snap = funcBody(publisher, 'makeSnapshot') ?? '';
    rule(/guard\s+scope\s*==\s*\.publicDomain\s+else\s*\{\s*return nil\s*\}/.test(snap), 'writer guards on the public-domain scope');
    rule(!/accountHistory|recentlyViewed|RecentlyViewed/.test(publisher), 'writer never reads account history');
    const home = swift('appApple/Packages/iHymnsKit/Sources/IHFeatures/TVHomeViewModel.swift');
    rule(/topShelf\.publish\(shelves:\s*shelves\(ownTV:\s*false\)\)/.test(home), 'banner is built with the own-TV switch off');

    // 3. Every scope change and sign-out empties the note first.
    const scopeFile = swift('appApple/Packages/iHymnsKit/Sources/IHFeatures/AppRootViewModel+ContentScope.swift');
    const firstClear = (body) => body != null && body.indexOf('TopShelfClearing.clearNow()') >= 0;
    const before = (body, later) => { const a = body.indexOf('TopShelfClearing.clearNow()'); const b = body.indexOf(later); return a >= 0 && (b < 0 || a < b); };
    const post = funcBody(scopeFile, 'post') ?? '';
    rule(firstClear(post) && before(post, 'NotificationCenter'), 'ContentScopeReset.post clears first');
    const apply = funcBody(scopeFile, 'applyContentScope') ?? '';
    rule(before(apply, 'clearContentScopedLocalData'), 'a .clear decision clears the banner before emptying the rest');
    const atOut = funcBody(scopeFile, 'clearContentScopeAtSignOut') ?? '';
    rule(before(atOut, 'ContentScopeReset.post') && before(atOut, 'clearContentScopedLocalData'), 'sign-out cleaning clears the banner first');
    for (const [rel, fn, call] of [
        ['AppRootViewModel+Auth.swift', 'signOut', 'sessionController.signOut()'],
        ['AppRootViewModel+DeviceSignIn.swift', 'signOutEverywhere', 'sessionController.signOutEverywhere()'],
    ]) {
        const body = funcBody(swift('appApple/Packages/iHymnsKit/Sources/IHFeatures/' + rel), fn) ?? '';
        rule(before(body, call), `${fn} clears the banner before it signs out`);
    }
    // Nothing else may post the reset notification by itself (it would skip the clearing).
    for (const f of under('Sources/IHFeatures/')) {
        if (f.endsWith('AppRootViewModel+ContentScope.swift')) continue;
        rule(!/\.post\(\s*name:\s*\.ihContentScopeDidReset/.test(swift(f)), `${f}: posts the reset only through ContentScopeReset.post`);
    }

    // 4. Wiring: App Group id, link scheme, embedding, permissions.
    const group = /appGroupID = "([^"]+)"/.exec(swift('appApple/Packages/iHymnsKit/Sources/IHTopShelf/TopShelfStore.swift'))?.[1];
    rule(!!group, 'App Group id found');
    for (const rel of ['appApple/Apps/iHymnsTV/iHymnsTV.entitlements', 'appApple/Apps/iHymnsTopShelf/iHymnsTopShelf.entitlements']) {
        rule(new RegExp('<string>' + (group ?? '\u0000') + '</string>').test(files.get(rel) ?? ''), `${rel} carries the App Group`);
    }
    rule((pbx.match(/CODE_SIGN_ENTITLEMENTS = Apps\/iHymnsTV\/iHymnsTV\.entitlements;/g) ?? []).length === 2, 'TV target uses its entitlements (Debug and Release)');
    rule((pbx.match(/CODE_SIGN_ENTITLEMENTS = Apps\/iHymnsTopShelf\/iHymnsTopShelf\.entitlements;/g) ?? []).length === 2, 'extension uses its entitlements (Debug and Release)');
    const tvTarget = /\/\* iHymnsTV \*\/ = \{\s*isa = PBXNativeTarget;[\s\S]*?buildPhases = \(([^)]*)\)/.exec(pbx)?.[1] ?? '';
    const embedId = [...tvTarget.matchAll(/([0-9A-F]{24}) \/\* Embed Foundation Extensions \*\//g)][0]?.[1];
    const embedPhase = embedId ? new RegExp(embedId + ' \\/\\* Embed Foundation Extensions \\*\\/ = \\{[\\s\\S]*?files = \\(([^)]*)\\)').exec(pbx)?.[1] ?? '' : '';
    rule(/iHymnsTopShelf\.appex in Embed Foundation Extensions/.test(embedPhase), 'the TV app embeds the extension');
    rule(/PRODUCT_BUNDLE_IDENTIFIER = app\.ihymns\.topshelf;/.test(pbx), 'extension bundle id is app.ihymns.topshelf');
    const scheme = /static let scheme = "([^"]+)"/.exec(swift('appApple/Packages/iHymnsKit/Sources/IHTopShelf/TopShelfLink.swift'))?.[1];
    rule(!!scheme && (files.get('appApple/Apps/iHymnsTV/Info.plist') ?? '').includes(`<string>${scheme}</string>`), 'TV Info.plist registers the link scheme');
    const router = swift('appApple/Packages/iHymnsKit/Sources/IHAppSupport/DeepLink.swift');
    rule(!!scheme && router.includes(`url.scheme?.lowercased() == "${scheme}"`), 'the link router understands the scheme');
    const root = swift('appApple/Packages/iHymnsKit/Sources/IHFeatures/TVRootView.swift');
    rule(/\.onOpenURL/.test(root) && /DeepLinkRouter\.resolve\(url\)/.test(root) && /selectSong\(songId:/.test(root), 'the TV app opens a tapped tile through the gated fetch');
    return bad;
}

/* ---------- run, then prove each rule can fail ---------- */
helperSelfTest();
let failed = 0;
const t = (name, ok) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name); if (!ok) failed++; };

const files = gather();
const bad = check(files);
t('every Top Shelf rule holds on the tree (' + bad.length + ' broken)', bad.length === 0);
bad.forEach((b) => console.log('        broken: ' + b));

const mutate = (name, rel, fn) => {
    const copy = new Map(files);
    const key = [...copy.keys()].find((k) => k.endsWith(rel));
    if (!key) { t('self-test: ' + name + ' (file ' + rel + ' found)', false); return; }
    const next = fn(copy.get(key));
    if (next === copy.get(key)) { t('self-test: ' + name + ' (mutation applied)', false); return; }
    copy.set(key, next);
    t('self-test: ' + name + ' is caught', check(copy).length > 0);
};
mutate('extension imports the sign-in module', 'iHymnsTopShelf/Sources/ContentProvider.swift', (s) => 'import IHAPI\n' + s);
mutate('extension uses the network', 'iHymnsTopShelf/Sources/ContentProvider.swift', (s) => s.replace('final class ContentProvider', 'let _ = URLSession.shared\nfinal class ContentProvider'));
mutate('note module gains a dependency', 'Package.swift', (s) => s.replace('.target(name: "IHTopShelf", swiftSettings', '.target(name: "IHTopShelf", dependencies: ["IHModels"], swiftSettings'));
mutate('writer drops the scope guard', 'TopShelfPublisher.swift', (s) => s.replace('guard scope == .publicDomain else { return nil }', ''));
mutate('writer uses account history', 'TopShelfPublisher.swift', (s) => s.replace('let sotd =', 'let _ = shelves.accountHistory\n        let sotd ='));
mutate('banner built with own-TV on', 'TVHomeViewModel.swift', (s) => s.replace('shelves(ownTV: false)', 'shelves(ownTV: true)'));
mutate('post no longer clears', 'AppRootViewModel+ContentScope.swift', (s) => s.replace('        TopShelfClearing.clearNow()\n', ''));
mutate('.clear branch no longer clears', 'AppRootViewModel+ContentScope.swift', (s) => s.replace(/            TopShelfClearing\.clearNow\(\) \/\/ H2: before anything else is emptied\n/, ''));
mutate('sign-out cleaning no longer clears', 'AppRootViewModel+ContentScope.swift', (s) => s.replace(/        TopShelfClearing\.clearNow\(\) \/\/ H2: first thing[^\n]*\n/, ''));
mutate('signOut no longer clears', 'AppRootViewModel+Auth.swift', (s) => s.replace(/        TopShelfClearing\.clearNow\(\)[^\n]*\n/, ''));
mutate('signOutEverywhere no longer clears', 'AppRootViewModel+DeviceSignIn.swift', (s) => s.replace(/        TopShelfClearing\.clearNow\(\)[^\n]*\n/, ''));
mutate('another file posts the reset itself', 'TVHomeView.swift', (s) => s + '\nfunc x() { NotificationCenter.default.post(name: .ihContentScopeDidReset, object: nil) }\n');
mutate('group id differs in the extension', 'iHymnsTopShelf.entitlements', (s) => s.replace('group.app.ihymns.tv', 'group.other'));
mutate('extension dropped from the embed phase', 'project.pbxproj', (s) => s.replace(/\t\t\t\t[0-9A-F]{24} \/\* iHymnsTopShelf\.appex in Embed Foundation Extensions \*\/,\n/, ''));
mutate('link scheme changed in the module', 'TopShelfLink.swift', (s) => s.replace('scheme = "ihymns"', 'scheme = "other"'));

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
