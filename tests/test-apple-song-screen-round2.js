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
/** Song picker views, found by what they do: a view named ...PickerView or ...BrowserView whose body builds song rows. */
const pickerViews = (files) => Object.entries(files).filter(([f]) => !f.includes('/Tests/')).flatMap(([file, text]) =>
    [...text.matchAll(/struct (\w+(?:Picker|Browser)View)\b/g)].map((m) => ({ file, name: m[1] })).filter((x) => /SongSummaryRow\(song/.test(structBody(text, x.name))));
const src = (files, decl) => fileDeclaring(files, decl)?.[1] ?? '';
function mapFile(files, decl, fn) {
    const hit = fileDeclaring(files, decl);
    if (!hit) throw new Error('mutation target missing: ' + decl);
    return { ...files, [hit[0]]: fn(hit[1]) };
}

const RULES = [
    {
        name: 'D-120 the now-playing strip lifts above the song buttons while ANY open song page shows them (one entry per page)',
        check(files) {
            const p = [];
            const nav = src(files, 'class AppNavigationState');
            if (!/var songPages: \[UUID: Bool\] = \[:\]/.test(nav)) p.push('the open song pages are not kept as one entry per page (UUID -> Bool)');
            if (!/var songPageSections: \[UUID: RootSection\]/.test(nav) || !/songPages\.contains \{ inShownSection\(\$0\.key\) && \$0\.value \}/.test(nav) || !/songPages\.keys\.contains \{ inShownSection\(\$0\) \}/.test(nav)) p.push('only pages of the section on screen count (a hidden tab must not keep the tab bar hidden or re-add itself, #2403 S-B)');
            if (!/var songBottomButtonsShowing: Bool \{ songPages\.contains \{ inShownSection\(\$0\.key\) && \$0\.value \} \}/.test(nav)) p.push('the strip does not lift when ANY page of the section on screen shows its buttons');
            if (/var songBottomButtonsShowing\s*=\s*(true|false)/.test(nav) || /var songBottomButtonsShowing: Bool\s*$/m.test(nav)) p.push('the lift is a single shared true/false flag again');
            const host = src(files, 'struct BottomStatusHost');
            if (!/\.padding\(\.bottom, navigationState\.bottomLift\)/.test(host)) p.push('the strip is not lifted by the real bottom height (D-125)');
            if (!/var bottomLift: CGFloat[\s\S]*?songBottomButtonsShowing \? Self\.songButtonsHeight : 0\) \+ setlistBar[\s\S]*?lift = tabBarHeight/.test(nav)) p.push('the lift is not (song buttons + set-list bar) on a song page and the tab bar height elsewhere');
            if (!/var tabBarHeight: CGFloat \{[\s\S]*?max\(0, \(inset - screenBottomInset\)\.rounded\(\)\)/.test(nav)) p.push('the tab bar height is not measured');
            if (!/\.onGeometryChange\(for: CGFloat\.self\) \{ \$0\.safeAreaInsets\.bottom \} action: \{ navigationState\.screenBottomInset = \$0 \}/.test(host)) p.push('the screen bottom edge is not measured (outside the strip inset)');
            const shellSrcT = src(files, 'struct AdaptiveTabShell');
            if (!/navigationState\.tabContentBottomInset = inset/.test(shellSrcT) || !/\.environment\(\\\.hostSection, section\)/.test(shellSrcT)) p.push('each tab does not report its bottom room and its section');
            const pager = src(files, 'struct SongPagerView');
            if (!/\.registersBottomBar\(height: barHeight\)/.test(pager)) p.push('the set-list bar does not tell the shell its height');
            if (/@ScaledMetric/.test(host)) p.push('the lift scales with text size, but the bar buttons stay about 36 points high');
            const reg = structBody(src(files, 'struct SongPageRegistration'), 'SongPageRegistration');
            // #2580: "open" comes from the window the page is in, never from onAppear/onDisappear, which iPhone
            // can send for a page that stays on screen.
            if (!/\.onScreenPresence\(of: buttonsShown\) \{ present in/.test(reg)) p.push('a page does not follow whether it is on screen, or does not update when its buttons slide away');
            if (/\.onAppear|\.onDisappear/.test(reg)) p.push('a page is counted from onAppear/onDisappear again (they can lie on iPhone, #2580)');
            if (!/let entry = present && inShell \? buttonsShown : nil/.test(reg)) p.push('a page does not add its own entry only while on screen inside the app shell (never in a sheet)');
            if (!/navigationState\?\.songPages\[token\] = entry/.test(reg)) p.push('a page does not set or remove only its own entry');
            if (!/@State private var token = UUID\(\)/.test(reg)) p.push('each page does not make its own key');
            const song = src(files, 'struct SongDetailView\\b: View');
            if (!/\.registersAsSongPage\(buttonsShown: !buttonsHidden/.test(song)) p.push('the song page is not in the list of open song pages');
            if (/songBottomButtonsShowing\s*=/.test(song)) p.push('the song page writes the old shared flag');
            const cmp = src(files, 'struct SongComparisonView\\b: View');
            if (!/\.registersAsSongPage\(buttonsShown: buttonsAtBottom\)/.test(cmp)) p.push('Compare is not in the list of open song pages (its buttons would be covered)');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'struct BottomStatusHost', (s) => s.replace('navigationState.bottomLift', '0')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('lift = tabBarHeight', 'lift = 0')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('inShownSection($0.key) && $0.value', '$0.value')),
            (f) => mapFile(f, 'struct SongPagerView', (s) => s.replace('.registersBottomBar(height: barHeight)', '')),
            (f) => mapFile(f, 'struct SongPageRegistration', (s) => s.replace('.onScreenPresence(of: buttonsShown)', '.onAppear')),
            (f) => mapFile(f, 'struct SongPageRegistration', (s) => s.replace('songPages[token] = entry', 'songPages.removeAll()')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('songPages.contains { inShownSection($0.key) && $0.value }', 'songPages.values.allSatisfy { $0 }')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('var songPages: [UUID: Bool] = [:]', 'var songPage = false')),
            (f) => mapFile(f, 'struct SongComparisonView\\b: View', (s) => s.replace('.registersAsSongPage(buttonsShown: buttonsAtBottom)', '')),
            (f) => mapFile(f, 'struct SongDetailView\\b: View', (s) => s.replace(/\.registersAsSongPage\(buttonsShown: !buttonsHidden[^\n]*\n/, '')),
        ],
    },
    {
        name: 'D-118 the tab bar is hidden while a song or Compare is open at compact width (iPhone), by the page and by the shell, on iOS only',
        check(files) {
            const view = src(files, 'struct SongDetailView\\b: View');
            const p = [];
            if (/for: \.tabBar\)/.test(view)) p.push('the song page has its own tab-bar modifier again (a hidden tab would re-add it, #2403 S-B; only the shell hides the tab bar)');
            const shell = src(files, 'struct AdaptiveTabShell');
            if (!/sectionContent\(section\)[\s\S]{0,400}?\.toolbarVisibility\(horizontalSizeClass == \.compact && navigationState\.songPageShowing \? \.hidden : \.automatic, for: \.tabBar\)/.test(shell)) p.push('the shell does not hide the tab bar on each tab while a song page or Compare is open at compact width');
            const nav = src(files, 'class AppNavigationState');
            if (!/var songPageShowing: Bool \{ songPages\.keys\.contains \{ inShownSection\(\$0\) \} \}/.test(nav)) p.push('"a song page is open" is not read from the list of open song pages');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'struct SongDetailView\\b: View', (s) => s.replace('.ihToolbarPrefers(.toolbarItems)', '.toolbarVisibility(.hidden, for: .tabBar).ihToolbarPrefers(.toolbarItems)')),
            (f) => mapFile(f, 'struct SongDetailView\\b: View', (s) => s.replace('.toolbarVisibility(buttonsHidden ? .hidden : .visible, for: .bottomBar)', '.toolbarVisibility(buttonsHidden ? .hidden : .visible, for: .bottomBar).toolbarVisibility(.hidden, for: .tabBar)')),
            (f) => mapFile(f, 'struct AdaptiveTabShell', (s) => s.replace('.automatic, for: .tabBar)', '.automatic, for: .navigationBar)')),
            (f) => mapFile(f, 'struct AdaptiveTabShell', (s) => s.replace('horizontalSizeClass == .compact && navigationState.songPageShowing ?', 'false ?')),
        ],
    },
    {
        name: 'D-120 the song scroll views leave room for the strip at the end, so Related Songs can be scrolled clear',
        check(files) {
            const p = [];
            const spread = Object.entries(files).find(([f]) => f.endsWith('SongDetailView+Spread.swift'))?.[1] ?? '';
            const n = (spread.match(/\.stripBottomMargin\(\)/g) ?? []).length;
            if (n < 2) p.push('both song scroll views must leave bottom room equal to the strip height (found ' + n + ')');
            const margin = src(files, 'struct StripBottomMargin');
            if (!/contentMargins\(\.bottom, inShell \? \(navigationState\?\.bottomStripHeight \?\? 0\) : 0, for: \.scrollContent\)/.test(margin)) p.push('the strip room is not applied only inside the app\'s own screens');
            const cmp = src(files, 'struct SongComparisonView\\b: View'), cmpn = (cmp.match(/\.stripBottomMargin\(\)/g) ?? []).length;
            if (cmpn < 2) p.push('both Compare scroll views must leave room for the strip (found ' + cmpn + ')');
            const comp = Object.entries(files).find(([f]) => f.endsWith('SongCompanionView.swift'))?.[1] ?? '';
            if ((comp.match(/\.stripBottomMargin\(\)/g) ?? []).length < 2) p.push('the companion pages must leave room for the strip');
            const host = src(files, 'struct BottomStatusHost');
            if (!/onGeometryChange\(for: CGFloat\.self\) \{ \$0\.size\.height \} action: \{ navigationState\.bottomStripHeight = \$0 \}/.test(host)) p.push('the strip height is not measured and shared');
            return p;
        },
        breaks: [
            (f) => Object.fromEntries(Object.entries(f).map(([k, v]) => [k, k.endsWith('SongDetailView+Spread.swift') ? v.replaceAll('.stripBottomMargin()', '') : v])),
            (f) => mapFile(f, 'struct BottomStatusHost', (s) => s.replace('navigationState.bottomStripHeight = $0', '_ = $0')),
            (f) => mapFile(f, 'struct StripBottomMargin', (s) => s.replace('inShell ?', 'true ?')),
            (f) => Object.fromEntries(Object.entries(f).map(([k, v]) => [k, k.endsWith('SongCompanionView.swift') ? v.replaceAll('.stripBottomMargin()', '') : v])),
            (f) => mapFile(f, 'struct SongComparisonView\\b: View', (s) => s.replaceAll('.stripBottomMargin()', '')),
        ],
    },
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
            if (!/\.onScreenPresence\(of: true\) \{ present in\s*onScreen = present/.test(mod) || !/release\(owner\)/.test(mod)) p.push('the song modifier does not track being on screen');
            if (!/onScreen: onScreen\)/.test(mod)) p.push('the song modifier does not pass onScreen to the rule');
            const pager = src(files, 'struct SongPagerView');
            if (!/\.onAppear \{ onScreen = true/.test(pager) || !/onScreen = false/.test(pager)) p.push('the pager does not track being on screen');
            if (!/SongKeepAwakeRules\.holdsAgainAfterReset\(reasonRaw:[^)]*\)?[^\n]*onScreen: onScreen\)/.test(pager)) p.push('the pager does not hold again after a sign-in or scope change');
            if (!/if isService, scenePhase == \.active, SongKeepAwakeRules\.holdsAgainAfterReset/.test(pager)) p.push('the pager holds again after a sign-in even when the app is in the background');
            if (!/phase == \.active, onScreen/.test(pager)) p.push('the pager holds again on foreground even when it is not on screen');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'struct SongKeepAwakeModifier', (s) => s.replace('onScreen: onScreen)', 'onScreen: true)')),
            (f) => mapFile(f, 'struct SongKeepAwakeModifier', (s) => s.replace('onScreen = present', 'onScreen = true')),
            (f) => mapFile(f, 'struct SongPagerView', (s) => s.replace('if isService, scenePhase == .active, SongKeepAwakeRules.holdsAgainAfterReset', 'if isService, SongKeepAwakeRules.holdsAgainAfterReset')),
        ],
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
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct ShowOnTVButton', (s) => s.replace('link.showOnTV(songId, from: window)', 'link.showOnTV(songId)')),
    },
    {
        name: 'review round 3: song rows in picker sheets (no question host) do not offer Show on TV (pickers found from the code)',
        check(files) {
            const p = [];
            const pickers = pickerViews(files);
            if (pickers.length < 3) p.push('expected at least 3 song picker views in the code, found ' + pickers.length);
            for (const { file, name } of pickers) {
                const t = structBody(files[file], name);
                if (/SongSummaryRow\(song\)/.test(t)) p.push(name + ' offers Show on TV in a sheet with no question host');
                else if (/Picker/.test(name) && !/SongSummaryRow\(song, offersShowOnTV: false\)/.test(t)) p.push(name + ' does not switch Show on TV off');
                else if (/Browser/.test(name) && !/SongSummaryRow\(song, offersShowOnTV: offersShowOnTV\)/.test(t)) p.push(name + ' does not pass its offersShowOnTV choice to the row');
            }
            // The "Add Songs" sheet is the one place that must say false; the inline side pane keeps the default.
            const sheet = src(files, 'private var addSongsSheet');
            if (!/SetlistCatalogueBrowserView\([\s\S]*?offersShowOnTV: false/.test(sheet)) p.push('the Add Songs sheet does not switch Show on TV off');
            const row = src(files, 'struct SongSummaryRow');
            if (!/showOnTVContextMenu\(songId: summary\.songId, isOffered: offersShowOnTV\)/.test(row)) p.push('the row ignores offersShowOnTV');
            const menu = src(files, 'func showOnTVContextMenu');
            if (!/if isOffered \{ contextMenu/.test(menu)) p.push('showOnTVContextMenu ignores isOffered');
            return p;
        },
        breaks: [
            (f) => { const x = pickerViews(f).find((q) => /Picker/.test(q.name)); return { ...f, [x.file]: f[x.file].replace('offersShowOnTV: false', 'offersShowOnTV: true') }; },
            (f) => mapFile(f, 'func showOnTVContextMenu', (s) => s.replace('if isOffered {', 'if true {')),
            (f) => mapFile(f, 'private var addSongsSheet', (s) => s.replace('offersShowOnTV: false', 'offersShowOnTV: true')),
        ],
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
        breaks: [
            (f) => mapFile(f, 'struct RootContainerView', (s) => s.replace(/(\.remoteLinkPrompts\(rootViewModel: viewModel\)\n\s*)\.environment\(nowPlayingViewModel\)\n/g, '$1')),
            (f) => mapFile(f, 'struct RootContainerView', (s) => s.replace(/\.environment\(navigationState\)/g, '')),
        ],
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
    const breaks = rule.breaks ?? [rule.breakIt];
    breaks.forEach((brk, n) => {
        let red = false;
        try { red = rule.check(brk(files)).length > 0; } catch (e) { console.log('  ERROR ' + e.message); }
        const label = rule.name.slice(0, 70) + (breaks.length > 1 ? ' [break ' + (n + 1) + ']' : '');
        if (red) console.log('  RED   ' + label);
        else { failures++; console.log('  NOT-RED  ' + label + '  (the guard cannot fail)'); }
    });
}
if (failures) { console.log('\n' + failures + ' problem(s)'); process.exit(1); }
console.log('\nOK');
