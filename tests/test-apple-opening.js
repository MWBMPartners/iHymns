/**
 * tests/test-apple-opening.js - the Apple apps' animated opening keeps its promises (D-050, D-051,
 * D-056, D-057; issues #2298 and #2275)
 *
 * ELI5: the opening is the short animation when iHymns starts. This test reads the Swift source as
 * text (Swift cannot be compiled in this sandbox) and checks the promises made to the owner: it plays
 * once per launch, it can be skipped on every platform, it respects Reduce Motion, VoiceOver ignores it,
 * the sound is off unless chosen, the cover is the exact brand burgundy, and every platform has the
 * Settings switch.
 *
 * NOTHING IS A TYPED FILE LIST: the opening's files are found by what they declare, and the platform
 * screens are found by the views they hold (CLAUDE.md rule #34). The bottom of this file breaks the input
 * one promise at a time and requires the checker to go red for each.
 *
 *   node tests/test-apple-opening.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { REPO, KIT_SOURCES, appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

const DESIGN = path.join(KIT_SOURCES, 'IHDesign');

/** Loads every non-test Swift file, comments and strings blanked where code is checked. */
function load() {
    const files = {};
    for (const f of appSwiftFiles()) files[f] = stripSwift(read(f));
    return files;
}

/** The first file whose code matches `re`, or undefined. */
const find = (files, re) => Object.keys(files).find((f) => re.test(files[f]));

function loadSide() {
    const colour = JSON.parse(fs.readFileSync(path.join(DESIGN, 'Resources/Colors.xcassets/BrandBurgundy.colorset/Contents.json'), 'utf8'));
    return {
        burgundy: colour.colors[0].color.components,
        audioExists: fs.existsSync(path.join(DESIGN, 'Resources/Audio/startup-sound.m4a')),
        package: fs.readFileSync(path.join(KIT_SOURCES, '..', 'Package.swift'), 'utf8'),
        keychainRule: read('.claude/CLAUDE.md').includes('Development and tests never write to the computer'),
    };
}

function runChecks(files, side) {
    const problems = [];
    const bad = (m) => problems.push(m);

    const view = find(files, /struct IHOpeningView\b/);
    const modifier = find(files, /struct IHOpeningModifier\b/);
    const policy = find(files, /enum IHOpeningSettings\b/);
    const sound = find(files, /class IHOpeningSound\b/);
    const timeline = find(files, /enum IHOpeningTimeline\b/);
    if (!view || !modifier || !policy || !sound || !timeline) { bad('O0: the opening files are missing'); return problems; }
    const V = files[view], M = files[modifier], P = files[policy], S = files[sound], T = files[timeline];
    const opening = [V, M, P, S, T].join('\n');

    // O1 timing and colour
    if (!/static let duration: Double = 2\.5\b/.test(T)) bad('O1: the full opening must last 2.5 seconds');
    if (!/\.still\(hold: [\d.]+, fade: [\d.]+\)/.test(T)) bad('O1: the still-with-fade mode is missing');
    const cover = /Color\("BrandBurgundy", bundle: \.module\)/.test(V);
    if (!cover) bad('O1: the cover must be the named colour BrandBurgundy');
    const c = side.burgundy;
    const hex = (v) => Math.round(parseInt(String(v), 16) || parseFloat(v) * 255);
    if (!(hex(c.red) === 0x7a && hex(c.green) === 0x1f && hex(c.blue) === 0x3d)) bad('O1: BrandBurgundy must be exactly #7a1f3d');
    if (/Color\(red:|Color\(white:|\.black\b|\.white\b/.test(V)) bad('O1: the opening draws only named brand colours, no raw colour numbers');

    // O2 Reduce Motion
    if (!/@Environment\(\\\.accessibilityReduceMotion\)/.test(M)) bad('O2: the opening must read Reduce Motion');
    if (!/IHOpeningMode\.choose\(reduceMotion: reduceMotion/.test(M)) bad('O2: Reduce Motion must choose the still mode');
    if (!/static func stillFrame[\s\S]{0,400}liftY: 0/.test(T)) bad('O2: the still frame must not move');
    if (/withAnimation|\.animation\(|\.transition\(/.test(opening)) bad('O2: no extra animation: the opening is the only motion');

    // O3 sound defaults and behaviour
    if (!/static let soundDefault = false/.test(P)) bad('O3: the opening sound must be off by default');
    if (!/static let showDefault = true/.test(P)) bad('O3: "Show opening" must be on by default');
    if (!/if soundOn && !isWatch \{ sound\.play\(\) \}/.test(M)) bad('O3: sound plays only when the switch is on, never on the Watch');
    if (!/\.ambient/.test(S) || !/\.mixWithOthers/.test(S)) bad('O3: sound must use the ambient category that mixes with other audio');
    if (/\.playback|\.soloAmbient|\.playAndRecord/.test(S)) bad('O3: sound must never take over the audio session');
    if (!side.audioExists || !/\.copy\("Resources\/Audio"\)/.test(side.package)) bad('O3: startup-sound.m4a must ship in the IHDesign resources');

    // O4 skip on every platform
    if (!/\.onTapGesture \{ onSkip\(\) \}/.test(V)) bad('O4: a tap must skip (iPhone, iPad, Vision, Mac, Watch)');
    if (!/\.onPlayPauseCommand \{ onSkip\(\) \}/.test(V)) bad('O4: Play/Pause must skip on Apple TV');
    if (!/\.onExitCommand \{ onSkip\(\) \}/.test(V)) bad('O4: Menu/Esc must skip on Apple TV and Mac');

    // O5 once per cold start, never in the background
    if (!/IHOpeningGate\.shared\.claim\(/.test(M)) bad('O5: the opening must ask the once-per-launch gate');
    if (!/isInForeground: scenePhase != \.background/.test(M)) bad('O5: the opening must not play in the background');
    const gate = P.match(/class IHOpeningGate[\s\S]*$/);
    if (!gate || !/guard !answered else \{ return false \}/.test(gate[0]) || !/answered = true/.test(gate[0])) bad('O5: the gate must answer for the whole launch the first time');
    if (/UserDefaults|AppStorage/.test(gate ? gate[0] : '')) bad('O5: "played" must live in memory only, so every cold start plays it again');

    // O6 hidden from accessibility, never traps focus
    if (!/\.accessibilityHidden\(true\)/.test(V)) bad('O6: the opening must be hidden from VoiceOver');
    if (/accessibilityLabel|accessibilityAddTraits|accessibilityElement/.test(V)) bad('O6: the opening must not add accessibility elements');
    if (!/Task\.sleep\(for: \.seconds\(mode\.duration\)\)/.test(M)) bad('O6: the opening must end by itself after its length');

    // O7 platforms: the opening is applied, and every platform has the switch
    const roots = [['WindowRootView', /struct WindowRootView\b/], ['TVRootView', /struct TVRootView\b/], ['WatchRootView', /struct WatchRootView\b/]];
    for (const [name, re] of roots) {
        const f = find(files, re);
        if (!f) { bad(`O7: ${name} not found`); continue; }
        if (!/\.ihOpening\(\)/.test(files[f])) bad(`O7: ${name} must play the opening`);
    }
    const rows = [['SettingsView (iPhone, iPad, Mac, Vision)', /struct SettingsView\b/], ['TVSettingsRemoteView (Apple TV)', /struct TVSettingsRemoteView\b/], ['WatchRootView (Watch)', /struct WatchRootView\b/]];
    for (const [name, re] of rows) {
        const f = find(files, re);
        if (!f || !/IHOpeningSettingsRows\(/.test(files[f])) bad(`O7: ${name} must show the Show opening switch`);
    }
    const store = find(files, /struct IHSettingsStore\b/);
    if (!store || !/IHOpeningSettings\.showKey/.test(files[store]) || !/IHOpeningSettings\.soundKey/.test(files[store])) bad('O7: IHSettingsStore must use the shared opening keys');
    const rowsView = V.match(/struct IHOpeningSettingsRows[\s\S]*$/);
    if (!rowsView || !/@AppStorage\(IHOpeningSettings\.showKey\)/.test(rowsView[0]) || !/@AppStorage\(IHOpeningSettings\.soundKey\)/.test(rowsView[0])) bad('O7: the Settings rows must use the shared keys');

    // O8 the Watch gets the very short still, no sound
    if (!/if isWatch \{ return \.watch \}/.test(T)) bad('O8: the Watch must always get the still');
    if (!/#if os\(watchOS\)\s*return/.test(S)) bad('O8: the Watch plays no sound');

    // O9 bitter acknowledgement; no Keychain
    const ack = find(files, /enum IHAcknowledgements\b/);
    if (!ack || !/name: "Bitter"/.test(files[ack]) || !/SIL Open Font License 1\.1/.test(files[ack])) bad('O9: the Bitter acknowledgement is missing');
    if (/Keychain|SecItem/.test(opening)) bad('O9: the opening must never touch the Keychain (rule #60)');
    if (!side.keychainRule) bad('O9: rule #60 not found, check the repo is intact');
    return problems;
}

if (process.argv[1] && process.argv[1].endsWith('test-apple-opening.js')) {
    const real = load();
    const side = loadSide();
    let passes = 0, failures = 0;
    const ok = (m) => { passes++; console.log('  ok  ' + m); };
    const no = (m) => { failures++; console.log('  FAIL ' + m); };
    const found = runChecks(real, side);
    if (found.length) found.forEach(no); else ok('the opening keeps every promise (O1 to O9)');

    /* ---- mutation proof: break one promise, the checker must go red ---- */
    const pick = (re) => Object.keys(real).find((f) => re.test(real[f]));
    const withSrc = (re, fn) => { const f = pick(re); return { ...real, [f]: fn(real[f]) }; };
    const mutations = [
        ['O1 duration not 2.5', withSrc(/enum IHOpeningTimeline\b/, (s) => s.replace('duration: Double = 2.5', 'duration: Double = 3.0')), /O1: the full/, side],
        ['O1 wrong cover colour', real, /O1: BrandBurgundy/, { ...side, burgundy: { red: '0xA8', green: '0x45', blue: '0x6A' } }],
        ['O1 raw colour numbers', withSrc(/struct IHOpeningView\b/, (s) => s + '\nlet x = Color(red: 1, green: 0, blue: 0)'), /O1: the opening draws only/, side],
        ['O2 Reduce Motion ignored', withSrc(/struct IHOpeningModifier\b/, (s) => s.replace('reduceMotion: reduceMotion', 'reduceMotion: false')), /O2: Reduce Motion must choose/, side],
        ['O2 extra animation', withSrc(/struct IHOpeningView\b/, (s) => s + '\nlet y = withAnimation { }'), /O2: no extra/, side],
        ['O3 sound on by default', withSrc(/enum IHOpeningSettings\b/, (s) => s.replace('soundDefault = false', 'soundDefault = true')), /O3: the opening sound must be off/, side],
        ['O3 sound ignores the switch', withSrc(/struct IHOpeningModifier\b/, (s) => s.replace('if soundOn && !isWatch', 'if !isWatch')), /O3: sound plays only/, side],
        ['O3 takes over audio', withSrc(/class IHOpeningSound\b/, (s) => s.replace('.ambient', '.playback')), /O3: sound must/, side],
        ['O3 sound file missing', real, /O3: startup-sound/, { ...side, audioExists: false }],
        ['O4 no skip on Apple TV', withSrc(/struct IHOpeningView\b/, (s) => s.replace('.onPlayPauseCommand { onSkip() }', '')), /O4: Play\/Pause/, side],
        ['O4 no tap skip', withSrc(/struct IHOpeningView\b/, (s) => s.replace('.onTapGesture { onSkip() }', '')), /O4: a tap/, side],
        ['O5 plays every time', withSrc(/struct IHOpeningModifier\b/, (s) => s.replace('IHOpeningGate.shared.claim(', 'IHOpeningGate().claim(')), /O5: the opening must ask/, side],
        ['O5 plays in background', withSrc(/struct IHOpeningModifier\b/, (s) => s.replace('scenePhase != .background', 'true')), /O5: the opening must not/, side],
        ['O5 remembers across launches', withSrc(/enum IHOpeningSettings\b/, (s) => s.replace('private var answered = false', 'private var answered = UserDefaults.standard.bool(forKey: "x")')), /O5: "played" must live/, side],
        ['O6 visible to VoiceOver', withSrc(/struct IHOpeningView\b/, (s) => s.replace('.accessibilityHidden(true)', '')), /O6: the opening must be hidden/, side],
        ['O6 never ends', withSrc(/struct IHOpeningModifier\b/, (s) => s.replace('Task.sleep(for: .seconds(mode.duration))', 'Task.sleep(for: .seconds(999))')), /O6: the opening must end/, side],
        ['O7 TV does not play it', withSrc(/struct TVRootView\b/, (s) => s.replace('.ihOpening()', '')), /O7: TVRootView must play/, side],
        ['O7 Watch has no switch', withSrc(/struct WatchRootView\b/, (s) => s.replace('IHOpeningSettingsRows(', 'EmptyView(')), /O7: WatchRootView/, side],
        ['O7 TV settings has no switch', withSrc(/struct TVSettingsRemoteView\b/, (s) => s.replace('IHOpeningSettingsRows()', '')), /O7: TVSettingsRemoteView/, side],
        ['O8 Watch plays the full movement', withSrc(/enum IHOpeningTimeline\b/, (s) => s.replace('if isWatch { return .watch }', '')), /O8: the Watch must/, side],
        ['O9 Bitter acknowledgement removed', withSrc(/enum IHAcknowledgements\b/, (s) => s.replace('name: "Bitter"', 'name: "Other"')), /O9: the Bitter/, side],
        ['O9 touches the Keychain', withSrc(/struct IHOpeningView\b/, (s) => s + '\nlet k = SecItemAdd'), /O9: the opening must never/, side],
    ];
    for (const [name, mutated, expect, sd] of mutations) {
        const got = runChecks(mutated, sd);
        if (got.some((p) => expect.test(p))) ok(`mutation caught: ${name}`);
        else no(`mutation NOT caught: ${name} (got ${got.length ? got.slice(0, 3).join(' | ') : 'no problems'})`);
    }
    console.log(`\n${passes} passed, ${failures} failed`);
    process.exit(failures ? 1 : 0);
}
