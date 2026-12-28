/**
 * tests/test-apple-duo-windows-and-screen.js - several windows, and words on a connected screen (#2283 steps 13 and 14)
 *
 * ELI5
 * ----
 * Two things must stay true. (1) Every window of the iPhone/iPad app keeps its OWN place, so a set list in one
 * window and a song in the other do not move together, while Siri/Shortcuts still reach the window you used
 * last. (2) The words on a projector, TV or AirPlay screen show only songs this reader may see (D-017): they
 * come only through the normal song fetch the server already filters, the screen is emptied the moment what
 * the reader may see changes, and it is switched on only when the reader asks. This guard reads the Swift
 * source and the Info.plist and fails if any of that wiring is unplugged.
 *
 * Derived from the tree, not typed (rule #34): the files that build a navigation state, the Info.plists, and
 * the files that use the scene-accessory API are found by searching. Comments are removed before looking.
 * Every rule is mutation-proven below: each edit breaks exactly the rule named, so none can be green by accident.
 * Usage: node tests/test-apple-duo-windows-and-screen.js
 */
import { read, stripSwift, selfTest, appSwiftFiles } from './lib/swift-source.js';
import { execSync } from 'node:child_process';
import path from 'node:path';

selfTest();
let failures = 0;
function check(name, cond) { if (cond) { console.log('  PASS  ' + name); } else { failures++; console.log('  FAIL  ' + name); } }

const kit = 'appApple/Packages/iHymnsKit/Sources/IHFeatures/';
const files = appSwiftFiles().filter((f) => !f.includes('/ScreenshotDemo/'));
const stripped = new Map(files.map((f) => [f, stripSwift(read(f))]));
const byName = (n) => stripped.get(kit + n) ?? '';
const root = path.resolve(process.cwd());
const plists = execSync('git ls-files "appApple/**/Info.plist"', { cwd: root }).toString().split('\n').filter(Boolean)
    .filter((f) => /IHAPIChannel/.test(read(f)) && !/iHymnsTV/.test(f));

/** Where in the app code a navigation state is CREATED (not the type's own file). */
const creators = (map) => [...map].filter(([f, s]) => /\bAppNavigationState\(\)/.test(s) && !/\/AppNavigationState\.swift$/.test(f)).map(([f]) => path.basename(f)).sort();
/** Files that name the outside-screen accessory types. */
const accessoryUsers = (map) => [...map].filter(([, s]) => /ExternalNonInteractiveAccessory|CameraCaptureAccessory|\.sceneAccessory\b/.test(s)).map(([f]) => path.basename(f)).sort();
/** Files that construct the presenter. */
const presenterBuilders = (map) => [...map].filter(([f, s]) => /\bPhonePresenter\(/.test(s) && !/PhonePresenter\.swift$/.test(f)).map(([f, s]) => [path.basename(f), s]);

const rules = (S, map, plistTexts) => {
    const app = [...map].find(([f]) => /Apps\/iHymns\/Sources\/IHymnsApp\.swift$/.test(f))?.[1] ?? '';
    const win = S.win, reg = S.reg, pres = S.pres, acc = S.acc, ctl = S.ctl, act = S.act;
    return [
        /* 0 */ ['every app Info.plist declares multiple scenes', plistTexts.length >= 1 && plistTexts.every((t) => /UIApplicationSupportsMultipleScenes<\/key>\s*<true\/>/.test(t))],
        /* 1 */ ['the App builds no navigation state of its own (each window builds its own)', !/AppNavigationState\(\)/.test(app) && /WindowGroup\s*\{\s*WindowRootView\(/.test(app)],
        /* 2 */ ['only the window root and the registry mailbox create a navigation state', JSON.stringify(creators(map)) === JSON.stringify(['RootContainerView.swift', 'WindowRegistry.swift', 'WindowRootView.swift'])],
        /* 3 */ ['App Intents get the registry mailbox, not a window state', /AppDependencyManager\.shared\.add\(dependency:\s*registry\.mailbox\)/.test(app)],
        /* 4 */ ['a window owns its state and its pending link in @State', /@State private var navigationState = AppNavigationState\(\)/.test(win) && /@State private var incomingDeepLink/.test(win)],
        /* 5 */ ['a window registers on appear and unregisters on disappear', /registry\.register\(id:\s*windowId,\s*state:\s*navigationState\)/.test(win) && /registry\.unregister\(id:\s*windowId\)/.test(win)],
        /* 6 */ ['a window marks itself active when its scene is active', /registry\.markActive\(id:\s*windowId\)/.test(win) && /scenePhase/.test(win)],
        /* 7 */ ['a window drains the mailbox when an intent writes to it', /registry\.mailbox\.pendingDeepLink[^]*?drainMailbox\(\)/.test(win) && /registry\.mailbox\.selectedSection[^]*?drainMailbox\(\)/.test(win)],
        /* 8 */ ['Mac menu commands act on the focused window', /@FocusedValue\(\\\.ihWindowNavigation\)/.test(app) && /focusedSceneValue\(\\\.ihWindowNavigation,\s*navigationState\)/.test(win)],
        /* 9 */ ['the mailbox goes to the active window and empties itself', /target\.pendingDeepLink\s*=\s*link/.test(reg) && /mailbox\.pendingDeepLink\s*=\s*nil/.test(reg) && /mailbox\.selectedSection\s*=\s*\.home/.test(reg)],
        /* 10 */ ['a new window is failure-safe: needs multiple scenes and handles an error from the system', /supportsMultipleScenes/.test(act) && /activateSceneSession\(for:\s*request\)\s*\{/.test(act) && /onFailure\(/.test(act)],
        /* 11 */ ['the song fetch for the outside screen is the normal API call only (server filters, D-017)', presenterBuilders(map).length === 1 && /songDetail\(id:\s*id\)/.test(presenterBuilders(map)[0][1])],
        /* 12 */ ['the presenter reads nothing but that fetch: no network, disk or offline store of its own', pres.length > 200 && !/URLSession|apiClient|offlineStore|FileManager|UserDefaults|IHAPI/.test(pres)],
        /* 13 */ ['a song the server hides or that fails to load leaves the screen EMPTY', /case \.unavailable,\s*\.failed:\s*projection\.clearSong\(\)/.test(pres.replace(/\s+/g, ' ').replace(/case \.unavailable, \.failed: projection/, 'case .unavailable, .failed: projection')) || /\.unavailable,\s*\.failed:\s*projection\.clearSong\(\)/.test(pres)],
        /* 14 */ ['the screen is emptied when the content scope or the sign-in changes', /onChange\(of:\s*rootViewModel\.appStatus\?\.contentScope\)[^\n]*presenter\?\.clear\(\)/.test(win) && /onChange\(of:\s*rootViewModel\.sessionState\.isSignedIn\)[^\n]*presenter\?\.clear\(\)/.test(win)],
        /* 15 */ ['an older answer arriving late cannot overwrite a newer request', /guard mine == generation else/.test(pres) && /generation \+= 1/.test(pres)],
        /* 16 */ ['the accessory is on only while the reader switched presenting on, in the active window', /presenter\.isOn && isActiveWindow/.test(acc)],
        /* 17 */ ['the accessory is gated to iOS 27.0 and draws the shared canvas', /#available\(iOS 27\.0,\s*\*\)/.test(acc) && /ProjectionCanvasView\(/.test(acc)],
        /* 18 */ ['only the accessory file touches the scene-accessory API, and never the camera one', JSON.stringify(accessoryUsers(map)) === JSON.stringify(['PhonePresentAccessory.swift']) && !/CameraCaptureAccessory/.test(acc)],
        /* 19 */ ['the presenter is offered only where the system supports it', /PhonePresenter\.isSupportedHere\s*\?\s*PhonePresenter\(/.test(app)],
        /* 20 */ ['the controls only drive the presenter (no fetch or scope decision of their own)', ctl.length > 200 && /presenter\.show\(songId:\s*songId\)/.test(ctl) && !/URLSession|apiClient|songDetail\(/.test(ctl)],
    ];
};
const names = ['win', 'reg', 'pres', 'acc', 'ctl', 'act'];
const files6 = { win: 'WindowRootView.swift', reg: 'WindowRegistry.swift', pres: 'PhonePresenter.swift', acc: 'PhonePresentAccessory.swift', ctl: 'PhonePresentControlsView.swift', act: 'SongPresentationActions.swift' };
const S = Object.fromEntries(names.map((n) => [n, byName(files6[n])]));
const plistTexts = plists.map(read);
const good = rules(S, stripped, plistTexts);
good.forEach(([n, c]) => check(n, c));
check('the Info.plist, window and presenter files were found in the tree', plists.length >= 1 && names.every((n) => S[n].length > 200));

// ---- mutation proof: each edit breaks exactly the rule(s) named, on the REAL source ----
const appFile = [...stripped.keys()].find((f) => /Apps\/iHymns\/Sources\/IHymnsApp\.swift$/.test(f));
const withApp = (fn) => { const m = new Map(stripped); m.set(appFile, fn(stripped.get(appFile))); return m; };
const withFile = (n, fn) => { const m = new Map(stripped); m.set(kit + files6[n], fn(S[n])); return m; };
const mut = [
    ['plist loses multiple scenes', [0], S, stripped, plistTexts.map((t) => t.replace('UIApplicationSupportsMultipleScenes</key>', 'X</key>'))],
    ['the App builds one shared navigation state again', [1, 2], S, withApp((a) => a + ' let n = AppNavigationState()'), plistTexts],
    ['a second file creates a navigation state', [2], S, (() => { const m = new Map(stripped); m.set(kit + 'HomeView.swift', (m.get(kit + 'HomeView.swift') ?? '') + ' let s = AppNavigationState()'); return m; })(), plistTexts],
    ['intents write to a window state, not the mailbox', [3], S, withApp((a) => a.replace('add(dependency: registry.mailbox)', 'add(dependency: someState)')), plistTexts],
    ['window state no longer per-window @State', [4], { ...S, win: S.win.replace('@State private var navigationState', 'private var navigationState') }, stripped, plistTexts],
    ['window never unregisters', [5], { ...S, win: S.win.replace('registry.unregister(id: windowId)', '') }, stripped, plistTexts],
    ['window never marks itself active', [6], { ...S, win: S.win.replace(/registry\.markActive\(id: windowId\)/g, '') }, stripped, plistTexts],
    ['window stops draining the mailbox', [7], { ...S, win: S.win.replace(/registry\.drainMailbox\(\)/g, '') }, stripped, plistTexts],
    ['Mac commands lose the focused window', [8], { ...S, win: S.win.replace('.focusedSceneValue(\\.ihWindowNavigation, navigationState)', '') }, stripped, plistTexts],
    ['mailbox never empties', [9], { ...S, reg: S.reg.replace('mailbox.pendingDeepLink = nil', '') }, stripped, plistTexts],
    ['new window has no error handler', [10], { ...S, act: S.act.replace('activateSceneSession(for: request) {', 'activateSceneSession(for: request, errorHandler: nil) //') }, stripped, plistTexts],
    ['presenter fetches songs another way', [11], S, withApp((a) => a.replace('model.songDetail(id: id)', 'URLSession.shared.fetch(id)')), plistTexts],
    ['presenter reads the offline store', [12], { ...S, pres: S.pres + ' let x = offlineStore' }, stripped, plistTexts],
    ['a hidden song keeps the old song on screen', [13], { ...S, pres: S.pres.replace('projection.clearSong()\n            problem', 'problem') }, stripped, plistTexts],
    ['a scope change no longer empties the screen', [14], { ...S, win: S.win.replace('.onChange(of: rootViewModel.appStatus?.contentScope) { _, _ in presenter?.clear() }', '') }, stripped, plistTexts],
    ['a late answer can overwrite a newer one', [15], { ...S, pres: S.pres.replace('guard mine == generation else { return result }', '') }, stripped, plistTexts],
    ['the screen turns on by itself', [16], { ...S, acc: S.acc.replace('presenter.isOn && isActiveWindow', 'isActiveWindow') }, stripped, plistTexts],
    ['no iOS 27 gate', [17], { ...S, acc: S.acc.replace('#available(iOS 27.0, *)', 'true') }, stripped, plistTexts],
    ['the camera accessory is used', [18], { ...S, acc: S.acc + ' CameraCaptureAccessory' }, stripped, plistTexts],
    ['another file registers an accessory', [18], S, (() => { const m = new Map(stripped); m.set(kit + 'HomeView.swift', (m.get(kit + 'HomeView.swift') ?? '') + ' .sceneAccessory { }'); return m; })(), plistTexts],
    ['presenter offered on every system', [19], S, withApp((a) => a.replace('PhonePresenter.isSupportedHere\n            ? ', '')), plistTexts],
    ['the controls fetch songs themselves', [20], { ...S, ctl: S.ctl + ' apiClient.x' }, stripped, plistTexts],
];
for (const [name, expected, s, map, pt] of mut) {
    const failed = rules(s, map, pt).flatMap(([, c], i) => (c ? [] : [i]));
    check("mutation: " + name + " -> breaks rule " + expected.map((i) => i + 1).join("+") + (JSON.stringify(failed) === JSON.stringify(expected) ? "" : " (got " + failed.map((i) => i + 1).join("+") + ")"), JSON.stringify(failed) === JSON.stringify(expected));
}
const empty = rules(Object.fromEntries(names.map((n) => [n, ''])), new Map(), []);
check('self-test: every rule fails on an empty tree', empty.every(([, c]) => !c));
if (failures) { console.log(failures + ' failed'); process.exit(1); }
console.log('OK');
