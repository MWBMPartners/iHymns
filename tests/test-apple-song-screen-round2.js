/**
 * tests/test-apple-song-screen-round2.js - guards for the second Opus review of the song screen (#2380, #2381)
 *
 * ELI5: the second review found places where the first round of tests could not see a fault (a sign-in
 * re-holding the screen for a song that is not showing, a question asked in the wrong window, a sheet
 * without the player). Swift cannot be compiled here, so this reads the Swift source as text, finds the
 * files by walking the tree (tests/lib/swift-source.js) and checks each rule; the run then damages the
 * source once per rule and requires that rule to go red (rule #34).
 *
 *   node tests/test-apple-song-screen-round2.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, stripSwift(read(f))]));
const fileDeclaring = (files, decl) => Object.entries(files).find(([f, s]) => !f.includes('/Tests/') && new RegExp(decl).test(s));
/** The text of `struct Name ... { ... }` (balanced braces) in one source, or ''. */
const structBody = (text, name) => {
    const at = text.search(new RegExp('struct ' + name + '\\b'));
    if (at < 0) return '';
    const open = text.indexOf('{', text.indexOf(name, at) + name.length);
    let depth = 0;
    for (let i = open; i < text.length; i++) {
        if (text[i] === '{') depth++;
        else if (text[i] === '}' && --depth === 0) return text.slice(at, i + 1);
    }
    return '';
};
const src = (files, decl) => fileDeclaring(files, decl)?.[1] ?? '';
function mapFile(files, decl, fn) {
    const hit = fileDeclaring(files, decl);
    if (!hit) throw new Error('mutation target missing: ' + decl);
    return { ...files, [hit[0]]: fn(hit[1]) };
}

const RULES = [
    {
        name: 'the end of the words is content height minus visible height, and the tracker uses that one function',
        check(files) {
            const p = [];
            const rules = src(files, 'enum ReadingChromeRules');
            if (!/static func maxOffset\(contentHeight: Double, containerHeight: Double\) -> Double \{\s*max\(contentHeight - containerHeight, 0\)\s*\}/.test(rules)) p.push('maxOffset is not content height minus container height');
            const tracker = src(files, 'struct ReadingScrollTracker');
            if (!/ReadingChromeRules\.maxOffset\(contentHeight:[\s\S]*?containerHeight:/.test(tracker)) p.push('the tracker does not take the end from ReadingChromeRules.maxOffset');
            if (/contentInsets\.bottom/.test(tracker)) p.push('the tracker adds the bottom inset to the end again');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct ReadingScrollTracker', (s) => s.replace('ReadingChromeRules.maxOffset(', 'geometry.contentInsets.bottom + ReadingChromeRules.maxOffset(')),
    },
    {
        name: 'a sign-in re-holds the screen only while the song or service is on screen (song and pager)',
        check(files) {
            const p = [];
            const mod = src(files, 'struct SongKeepAwakeModifier');
            const rules = src(files, 'enum SongKeepAwakeRules');
            if (!/holdsAgainAfterReset\(reasonRaw: String\?, onScreen: Bool\)[^{]*\{\s*onScreen &&/.test(rules)) p.push('the rule does not require the song to be on screen');
            if (!/\.onAppear \{ onScreen = true/.test(mod) || !/\.onDisappear \{ onScreen = false/.test(mod)) p.push('the song modifier does not track being on screen');
            if (!/onScreen: onScreen\)/.test(mod)) p.push('the song modifier does not pass onScreen to the rule');
            const pager = src(files, 'struct SongPagerView');
            if (!/\.onAppear \{ onScreen = true/.test(pager) || !/onScreen = false/.test(pager)) p.push('the pager does not track being on screen');
            if (!/SongKeepAwakeRules\.holdsAgainAfterReset\(reasonRaw:[^)]*\)?[^\n]*onScreen: onScreen\)/.test(pager)) p.push('the pager does not hold again after a sign-in or scope change');
            if (!/if isService, scenePhase == \.active, SongKeepAwakeRules\.holdsAgainAfterReset/.test(pager)) p.push('the pager holds again after a sign-in even when the app is in the background');
            if (!/phase == \.active, onScreen/.test(pager)) p.push('the pager holds again on foreground even when it is not on screen');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongKeepAwakeModifier', (s) => s.replace('onScreen: onScreen)', 'onScreen: true)')),
    },
    {
        name: 'the Show on TV question goes to the window that was tapped (one id per window, in every sheet too)',
        check(files) {
            const p = [];
            const btn = structBody(src(files, 'struct ShowOnTVButton'), 'ShowOnTVButton');
            if (!/link\.showOnTV\(songId, from: window\)/.test(btn)) p.push('the button does not say which window it is in');
            const prompts = structBody(src(files, 'struct RemoteLinkPrompts'), 'RemoteLinkPrompts');
            if (!/registerPromptHost\(hostId, window: window\)/.test(prompts) || !/isPromptHost\(hostId, window: window\)/.test(prompts)) p.push('the question host is not kept per window');
            if (!/link\.showOnTV\(songId, from: window\)/.test(prompts)) p.push('"Try again" loses the window');
            const root = src(files, 'struct RootContainerView');
            const n = (root.match(/\.environment\(\\\.ihPromptWindow, promptWindowId\)/g) ?? []).length;
            if (n < 3) p.push('the window id is not set at the root and inside both sheets (found ' + n + ')');
            // Review round 3: the root's question host reads the id from where it hangs, so the id must be applied AFTER (outside) the last root-level remoteLinkPrompts.
            const lastPrompts = root.lastIndexOf('.remoteLinkPrompts(');
            const lastWindow = root.lastIndexOf('.environment(\\.ihPromptWindow, promptWindowId)');
            if (lastPrompts < 0 || lastWindow < lastPrompts) p.push('the root window id is applied before (inside) the root question host, so the host reads the default id');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct ShowOnTVButton', (s) => s.replace('link.showOnTV(songId, from: window)', 'link.showOnTV(songId)')),
    },
    {
        name: 'review round 3: song rows in picker sheets (no question host) do not offer Show on TV',
        check(files) {
            const p = [];
            for (const decl of ['struct SongComparisonPickerView', 'struct RemoteSongPickerView', 'struct SetlistCatalogueBrowserView']) {
                const t = src(files, decl);
                if (!t) p.push(decl + ' not found');
                else if (/SongSummaryRow\(song\)/.test(t) || !/SongSummaryRow\(song, offersShowOnTV: false\)/.test(t)) p.push(decl + ' offers Show on TV in a sheet with no question host');
            }
            const row = src(files, 'struct SongSummaryRow');
            if (!/showOnTVContextMenu\(songId: summary\.songId, isOffered: offersShowOnTV\)/.test(row)) p.push('the row ignores offersShowOnTV');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct RemoteSongPickerView', (s) => s.replace('offersShowOnTV: false', 'offersShowOnTV: true').replace('SongSummaryRow(song, offersShowOnTV: true)', 'SongSummaryRow(song)')),
    },
    {
        name: 'review round 3: moving the root window id back above the root question host is caught',
        check: (files) => {
            const root = src(files, 'struct RootContainerView');
            const lastPrompts = root.lastIndexOf('.remoteLinkPrompts(');
            const lastWindow = root.lastIndexOf('.environment(\\.ihPromptWindow, promptWindowId)');
            return lastPrompts < 0 || lastWindow < lastPrompts ? ['root window id is above the root question host'] : [];
        },
        breakIt: (f) => mapFile(f, 'struct RootContainerView', (s) => {
            const line = '            .environment(\\.ihPromptWindow, promptWindowId)\n';
            const i = s.lastIndexOf(line);
            const j = s.lastIndexOf('            .remoteLinkPrompts(');
            return s.slice(0, j) + line + s.slice(j, i) + s.slice(i + line.length);
        }),
    },
    {
        name: 'both app sheets state the player (the song page needs it) and the navigation state themselves',
        check(files) {
            const root = src(files, 'struct RootContainerView');
            const p = [];
            for (const [label, re] of [['now-playing sheet', /\.sheet\(isPresented: \$nowPlayingViewModel\.isPresentingSongDetail\)\s*\{[\s\S]*?\n            \}\n/], ['deep-link sheet', /\.sheet\(item: \$presentedDeepLink\)\s*\{[\s\S]*?\n            \}\n/]]) {
                const body = root.match(re)?.[0] ?? '';
                if (!body) p.push(label + ' not found');
                else if (!/\.environment\(nowPlayingViewModel\)/.test(body)) p.push(label + ' does not carry the player (SongMediaSection would crash)');
                else if (!/\.environment\(navigationState\)/.test(body)) p.push(label + ' does not carry the navigation state');
            }
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct RootContainerView', (s) => s.replace(/(\.remoteLinkPrompts\(rootViewModel: viewModel\)\n\s*)\.environment\(nowPlayingViewModel\)\n/g, '$1')),
    },
    {
        name: 'the lyric style passes the "size already follows the device text size" flag and the extra line spacing',
        check(files) {
            const mod = src(files, 'struct LyricLineStyleModifier');
            const p = [];
            if (!/sizeAlreadyFollowsDeviceTextSize: followsDeviceTextSize/.test(mod)) p.push('the flag is not passed to lyricFont (the dyslexia font would scale twice)');
            if (!/followsDeviceTextSize \? lineSpacing\.extraPoints : 0/.test(mod)) p.push('the extra line spacing is not tied to the song screen');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct LyricLineStyleModifier', (s) => s.replace('sizeAlreadyFollowsDeviceTextSize: followsDeviceTextSize', 'sizeAlreadyFollowsDeviceTextSize: false')),
    },
    {
        name: 'one ServiceMirrorController for the whole app: only RemoteLinkController may build one',
        check(files) {
            const p = [];
            for (const [f, s] of Object.entries(files)) {
                if (f.includes('/Tests/')) continue;
                if (/ServiceMirrorController\(/.test(s) && !/RemoteLinkController\.shared\.serviceMirror\s*\{/.test(s) && !/final class ServiceMirrorController|class ServiceMirrorController/.test(s)) p.push(f + ' builds its own ServiceMirrorController');
            }
            const view = src(files, 'struct RemoteControlView');
            if (!/RemoteLinkController\.shared\.serviceMirror\s*\{/.test(view)) p.push('the TV Remote screen does not ask the shared controller for the mirror');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct RemoteControlView', (s) => s.replace('RemoteLinkController.shared.serviceMirror {', 'Optional.some {')),
    },
    {
        name: 'S4: the shared appearance is applied outside EVERY presenting modifier, not just .sheet',
        check(files) {
            const root = src(files, 'struct RootContainerView');
            const p = [];
            const at = root.lastIndexOf('AppearanceEnvironment(theme:');
            if ((root.match(/AppearanceEnvironment\(theme:/g) ?? []).length !== 1) p.push('the appearance is not applied exactly once');
            for (const m of ['.sheet(', '.fullScreenCover(', '.popover(', '.confirmationDialog(', '.alert(', '.remoteLinkPrompts(', '.mergeAskDialog(', '.deletionCancelledNotice(']) {
                if (root.lastIndexOf(m) > at) p.push(m + ' comes after the appearance, so what it presents loses the reading style');
            }
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct RootContainerView', (s) => s.replace(/(\.modifier\(AppearanceEnvironment\(theme: settingsViewModel\.theme\)\))/, '$1\n            .deletionCancelledNotice(viewModel)')),
    },
    {
        name: 'the Mac "..." menu rule and the width rule are the tested functions, and Share is kept (disabled) while loading',
        check(files) {
            const p = [];
            const bar = src(files, 'struct SongDetailToolbarContent');
            if (!/SongButtonPlan\.showsMoreMenu\(on: SongButtonPlan\.current, extrasInBar: more\.showsExtrasInBar\)/.test(bar)) p.push('the bar does not use SongButtonPlan.showsMoreMenu');
            const view = src(files, 'struct SongDetailView\\b: View');
            if (!/showsExtrasInBar: SongButtonPlan\.showsMoreButtons\(on: SongButtonPlan\.current, isCompactWidth: horizontalSizeClass == \.compact\)/.test(view)) p.push('the extra buttons ignore the window width');
            const menu = src(files, 'struct SongMoreMenu');
            if (!/\} else \{[\s\S]{0,160}Label\("Share"[\s\S]{0,120}\.disabled\(true\)/.test(menu)) p.push('Share vanishes while the song loads (the bar shifts)');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongDetailToolbarContent', (s) => s.replace('SongButtonPlan.showsMoreMenu(on: SongButtonPlan.current, extrasInBar: more.showsExtrasInBar)', 'true')),
    },
    {
        name: 'the pinch preview is cleared when the panel goes away, and the size buttons are hittable across 44 points',
        check(files) {
            const p = [];
            const pinch = src(files, 'struct PinchToResize');
            if (!/\.onDisappear \{ live = nil \}/.test(pinch)) p.push('a pinch preview can be left behind');
            const panel = src(files, 'struct SongReadingOptionsView');
            if ((panel.match(/frame\(minWidth: 44, minHeight: 44\)\.contentShape\(Rectangle\(\)\)/g) ?? []).length < 2) p.push('the size buttons are only hittable on their glyph');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct PinchToResize', (s) => s.replace('.onDisappear { live = nil }', '')),
    },
    {
        name: 'Settings: Hide Buttons only on iOS, Keep Screen Awake not on Vision, small print generated from what exists',
        check(files) {
            const st = src(files, 'struct SettingsView');
            const p = [];
            if (!/#if !os\(visionOS\)[^#]*Toggle\("Keep Screen Awake on a Song"/.test(st)) p.push('the keep-awake switch is shown on Vision where it does nothing');
            if (!/SettingsFooterText\.accessibility\(hasHideButtons: Self\.hasHideButtons, hasKeepAwake: Self\.hasKeepAwake\)/.test(st)) p.push('the small print is not built from the switches that exist');
            if (/Text\("Letter Style sets/.test(st)) p.push('the small print is typed again as plain text');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SettingsView', (s) => s.replace('#if !os(visionOS)', '#if true')),
    },
];

let failures = 0;
const files = load();
console.log('Apple song screen, review round 2 (#2380, #2381)');
for (const rule of RULES) {
    const problems = rule.check(files);
    if (problems.length === 0) console.log('  PASS  ' + rule.name);
    else { failures++; console.log('  FAIL  ' + rule.name + '\n        ' + problems.slice(0, 5).join('\n        ')); }
}
console.log('Mutation proof (each break must turn its own rule red)');
for (const rule of RULES) {
    let red = false;
    try { red = rule.check(rule.breakIt(files)).length > 0; } catch (e) { console.log('  ERROR ' + e.message); }
    if (red) console.log('  RED   ' + rule.name.slice(0, 70));
    else { failures++; console.log('  NOT-RED  ' + rule.name + '  (the guard cannot fail)'); }
}
if (failures) { console.log('\n' + failures + ' problem(s)'); process.exit(1); }
console.log('\nOK');
