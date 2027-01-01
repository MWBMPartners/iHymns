/**
 * tests/test-apple-song-screen.js - the Apple song screen keeps the owner's reading decisions (#2380, #2381)
 *
 * ELI5: the owner decided how a song should look and behave on the Apple apps: the title once, the words
 * first, the copyright line under the words, a plain letter style, one "Aa" panel, four buttons on the
 * iPhone, buttons that fade while reading, a TV button that is always there. Swift cannot be compiled in
 * this sandbox, so this test reads the Swift source as text and checks each decision is still in the code.
 *
 * NOTHING IS A TYPED FILE LIST: every app Swift file is found by walking the tree (tests/lib/swift-source.js),
 * and a file is found by the NAME of the thing it declares, so a split into a new file does not go unnoticed.
 *
 * MUTATION PROOF: each rule below carries a `break` that damages the source the way a careless edit would;
 * the run requires every rule to go red for its own break (rule #34). Run on every execution.
 *
 *   node tests/test-apple-song-screen.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

/** All comment-stripped app source joined, with the file each piece came from. */
const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, stripSwift(read(f))]));
const joined = (files) => Object.values(files).join('\n');
/** The source of the file that declares `decl` (a regex source). */
const fileDeclaring = (files, decl) => Object.entries(files).find(([f, s]) => !f.includes('/Tests/') && new RegExp(decl).test(s));

/** The text of `struct Name ... { ... }` (balanced braces) inside one file's source, or ''. */
const structBody = (src, name) => {
    const at = src.search(new RegExp('struct ' + name + '\\b'));
    if (at < 0) return '';
    const open = src.indexOf('{', src.indexOf(name, at) + name.length);
    let depth = 0;
    for (let i = open; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}' && --depth === 0) return src.slice(at, i + 1);
    }
    return '';
};

/** @type {{name:string, decision:string, check:(files:Record<string,string>)=>string[], breakIt:(files:Record<string,string>)=>Record<string,string>}[]} */
const RULES = [
    {
        name: 'D-079 the title is drawn once: the top bar shows it only after the page title has scrolled away',
        check(files) {
            const p = [];
            const view = fileDeclaring(files, 'struct SongDetailView\\b: View');
            if (!view) return ['SongDetailView not found'];
            if (!/\.navigationTitle\(\s*SongHeaderRules\.barShowsTitle\(scrollOffset:\s*scrollOffset\)\s*\?\s*navigationTitleText\s*:\s*""\s*\)/.test(view[1])) p.push('the navigation title is not gated by SongHeaderRules.barShowsTitle');
            if (/\.navigationTitle\(\s*navigationTitleText\s*\)/.test(view[1])) p.push('the navigation title is always the song title (drawn twice)');
            const spread = fileDeclaring(files, 'var readingLayout')?.[1] ?? '';
            if ((spread.match(/\.trackReading\(offset: \$scrollOffset, buttonsHidden: \$buttonsHidden\)/g) ?? []).length < 2) p.push('both reading layouts must report their scroll position');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongDetailView\\b: View', (s) => s.replace('SongHeaderRules.barShowsTitle(scrollOffset: scrollOffset) ? navigationTitleText : ""', 'navigationTitleText')),
    },
    {
        name: 'D-079 words first, copyright directly under them, "About this song" at the end',
        check(files) {
            const p = [];
            const view = fileDeclaring(files, 'struct SongDetailView\\b: View')?.[1] ?? '';
            const body = view.match(/private func loadedContent[\s\S]*?\n    \}\n/)?.[0] ?? '';
            const at = (re) => body.search(re);
            const [lyrics, copy, about] = [at(/lyricComponents\(detail\)/), at(/SongCopyrightView\(detail: detail\)/), at(/aboutThisSong\(detail\)/)];
            if (lyrics < 0 || copy < 0 || about < 0) p.push('loadedContent lacks the words, the copyright line or "About this song"');
            else if (!(lyrics < copy && copy < about)) p.push('the order must be words, then copyright, then About this song');
            if (/SongMetadataView\(detail: detail, rootViewModel: rootViewModel\)/.test(body)) p.push('details still sit in the main column before the words');
            if (!/Text\("About this song"\)/.test(view)) p.push('no "About this song" heading');
            const spread = fileDeclaring(files, 'func wordsColumn')?.[1] ?? '';
            const col = spread.match(/func wordsColumn[\s\S]*?\n    \}\n/)?.[0] ?? '';
            if (!/SongCopyrightView\(detail: detail\)/.test(col)) p.push('the two-page layout lost the copyright line under the words');
            const meta = fileDeclaring(files, 'struct SongMetadataView\\b')?.[1] ?? '';
            const metaBody = meta.match(/struct SongMetadataView[\s\S]*?\n    \}\n/)?.[0] ?? '';
            if (/rightsSection/.test(metaBody)) p.push('the details block still draws the copyright line');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongDetailView\\b: View', (s) => s.replace('lyricComponents(detail)\n            SongCopyrightView(detail: detail)', 'SongCopyrightView(detail: detail)\n            lyricComponents(detail)')),
    },
    {
        name: 'D-079 number, songbook and writer are ONE line under the title (not two HStacks)',
        check(files) {
            const h = fileDeclaring(files, 'struct SongDetailHeaderView')?.[1] ?? '';
            const p = [];
            if (!/SongHeaderRules\.detailLine\(/.test(h)) p.push('the header does not use the one-line rule');
            if (/HStack\(spacing: 8\)/.test(h)) p.push('the header still builds a separate number/songbook row');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongDetailHeaderView', (s) => s.replace('SongHeaderRules.detailLine(', 'String(describing: ')),
    },
    {
        name: 'D-078/D-080 one "Aa" button, four everyday buttons, the rest under "..."; the old size buttons are gone',
        check(files) {
            const p = [];
            const tb = structBody(fileDeclaring(files, 'struct SongDetailToolbarContent')?.[1] ?? '', 'SongDetailToolbarContent');
            if (!/Text\("Aa"\)/.test(tb) || !/isPresentingReadingOptions = true/.test(tb)) p.push('no "Aa" button that opens the panel');
            if (/textformat\.size\.(smaller|larger)/.test(tb)) p.push('the two small size buttons are still in the toolbar');
            if (!/Add to Favourites/.test(tb) || !/Add to Setlist/.test(tb) || !/ShowOnTVButton\(songId: songId\)/.test(tb)) p.push('Favourite, Add to Set List or Show on TV is missing from the visible buttons');
            if (/ShareLink|Save for Offline|Compare With/.test(tb)) p.push('a button that belongs under "..." is in the visible toolbar');
            const more = structBody(fileDeclaring(files, 'struct SongMoreMenu')?.[1] ?? '', 'SongMoreMenu');
            for (const need of ['Compare With', 'Save for Offline', 'ShareLink', 'SongPresentationMenuItems']) if (!more.includes(need)) p.push('the "..." menu lacks ' + need);
            const cmp = fileDeclaring(files, 'struct SongCompareEntryModifier')?.[1] ?? '';
            if (/\.toolbar\s*\{/.test(cmp)) p.push('Compare adds a button of its own again');
            const pres = fileDeclaring(files, 'struct SongPresentationActionsModifier')?.[1] ?? '';
            if (/\.toolbar\s*\{/.test(pres)) p.push('Show on Screen adds a second menu of its own');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongDetailToolbarContent', (s) => s.replace('Text("Aa").font(.headline)', 'Label("Smaller Text", systemImage: "textformat.size.smaller")')),
    },
    {
        name: 'D-078 the Aa panel holds size, letter style, line spacing and chords; pinching resizes both layouts',
        check(files) {
            const panel = fileDeclaring(files, 'struct SongReadingOptionsView')?.[1] ?? '';
            const p = [];
            for (const need of ['IHReadingSize.smaller', 'IHReadingSize.bigger', 'ReadingStylePicker()', 'ReadingLineSpacingPicker()', 'Show Chords']) if (!panel.includes(need)) p.push('the panel lacks ' + need);
            if (!/MagnifyGesture\(\)/.test(panel)) p.push('no pinch gesture');
            if (!/IHReadingSize\.pinched\(/.test(panel)) p.push('the pinch does not use the tested clamp');
            const spread = fileDeclaring(files, 'var readingLayout')?.[1] ?? '';
            if ((spread.match(/\.pinchToResize\(\$textScale, live: \$livePinchScale\)/g) ?? []).length < 2) p.push('both reading layouts must take the pinch');
            const view = fileDeclaring(files, 'struct SongDetailView\\b: View')?.[1] ?? '';
            if (!/SongReadingOptionsView\(textScale: \$textScale/.test(view)) p.push('the song screen does not present the panel');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongReadingOptionsView', (s) => s.replace('ReadingLineSpacingPicker()', 'EmptyView()')),
    },
    {
        name: 'D-077 words are Plain by default; Book and Dyslexia-Friendly are choices; system or bundled fonts only (D-031)',
        check(files) {
            const m = fileDeclaring(files, 'enum IHReadingMode')?.[1] ?? '';
            const p = [];
            if (!/case plain\s+case book\s+case dyslexiaFriendly/.test(m)) p.push('the three styles are not plain, book, dyslexiaFriendly');
            if (!/defaultValue: IHReadingMode = \.plain/.test(m)) p.push('the default style is not Plain');
            if (!/case \.plain:\s*return \.system\(size: size, weight: \.regular, design: \.default\)/.test(m)) p.push('Plain is not the default system letters');
            if (!/case \.book:\s*return \.system\(size: size, weight: \.regular, design: \.serif\)/.test(m)) p.push('Book is not the system serif');
            const customs = [...m.matchAll(/\.custom\(([^,]+),/g)].map((x) => x[1].trim());
            if (customs.some((c) => c !== 'fontName')) p.push('a font other than the bundled dyslexia face is named');
            const st = fileDeclaring(files, 'struct SettingsView')?.[1] ?? '';
            if (!/ReadingStylePicker\(\)/.test(st)) p.push('Settings does not offer the letter style choice');
            // Book and line spacing are device-only: never in the shared registry bindings.
            const map = fileDeclaring(files, 'enum ProfileSettingBindings')?.[1] ?? '';
            if (/ihLyricsBookStyle|ihLyricsLineSpacing/.test(map)) p.push('a device-only reading choice was added to the shared registry bindings without a registry entry');
            return p;
        },
        breakIt: (f) => mapFile(f, 'enum IHReadingMode', (s) => s.replace('defaultValue: IHReadingMode = .plain', 'defaultValue: IHReadingMode = .book')),
    },
    {
        name: 'D-027 words follow the phone\'s text size: 20/22 point start scaled by Dynamic Type; follow screens read the person\'s size',
        check(files) {
            const ty = fileDeclaring(files, 'struct LyricLineStyleModifier')?.[1] ?? '';
            const p = [];
            if (!/@ScaledMetric\(relativeTo: \.body\)/.test(ty)) p.push('the lyric style does not scale with Dynamic Type');
            if (!/IHReadingSize\.base\(isCompactWidth:/.test(ty)) p.push('the starting size is not the 20/22 point rule');
            const comp = fileDeclaring(files, 'struct SongComponentView')?.[1] ?? '';
            if ((comp.match(/followsDeviceTextSize: true/g) ?? []).length < 2) p.push('the words on the song screen do not follow the device text size');
            const live = fileDeclaring(files, 'struct LiveFollowingView')?.[1] ?? '';
            if (!/@AppStorage\(IHReadingKeys\.textScale\)/.test(live) || /textScale:\s*1\.0/.test(live)) p.push('live followers do not read at their own chosen size');
            const proj = fileDeclaring(files, 'struct ProjectionCanvasView')?.[1] ?? '';
            if (/followsDeviceTextSize: true/.test(proj)) p.push('the TV projector must keep its own fixed sizing');
            const env = fileDeclaring(files, 'struct AppearanceEnvironment')?.[1] ?? '';
            if (!/IHReadingStyleChoice\(dyslexia: dyslexiaReading, book: bookReadingStyle\)/.test(env) || !/ihLineSpacing/.test(env)) p.push('the app does not hand the reading choices to every screen');
            const root = fileDeclaring(files, 'struct RootContainerView')?.[1] ?? '';
            // Review S4: sheets take the look of the view they hang from, so the appearance goes on LAST.
            const at = root.lastIndexOf('AppearanceEnvironment(theme:');
            if ((root.match(/AppearanceEnvironment\(theme:/g) ?? []).length !== 1 || at < root.lastIndexOf('.sheet(')) p.push('the shared appearance is not applied outside every sheet, so sheets lose the reading style');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct LyricLineStyleModifier', (s) => s.replace('@ScaledMetric(relativeTo: .body)', '@State')),
    },
    {
        name: 'D-094 buttons hide while scrolling down, return on tap, switch in Settings, never while VoiceOver runs',
        check(files) {
            const p = [];
            const rules = fileDeclaring(files, 'enum ReadingChromeRules')?.[1] ?? '';
            if (!/guard enabled, !voiceOverRunning else \{ reset\(at: offset\); hidden = false; return false \}/.test(rules)) p.push('the rule can hide the buttons while VoiceOver is running or with the switch off');
            const tracker = fileDeclaring(files, 'struct ReadingScrollTracker')?.[1] ?? '';
            if (!/accessibilityVoiceOverEnabled/.test(tracker) || !/voiceOverRunning: voiceOverRunning/.test(tracker)) p.push('the tracker does not read whether VoiceOver is running');
            if (!/TapGesture\(\)\.onEnded \{ tracker\.show\(\); set\(false\) \}/.test(tracker)) p.push('tapping the words does not bring the buttons back');
            if (!/accessibilityReduceMotion/.test(tracker)) p.push('the slide ignores Reduce Motion');
            const view = fileDeclaring(files, 'struct SongDetailView\\b: View')?.[1] ?? '';
            if (!/\.toolbarVisibility\(buttonsHidden \? \.hidden : \.visible, for: \.bottomBar\)/.test(view)) p.push('the song screen does not hide its bottom bar from the state');
            const st = fileDeclaring(files, 'struct SettingsView')?.[1] ?? '';
            if (!/Toggle\("Hide Buttons While Reading"/.test(st)) p.push('Settings has no switch for hiding the buttons');
            const keys = fileDeclaring(files, 'enum IHReadingKeys')?.[1] ?? '';
            if (!/fadeButtons = "ihFadeSongButtons"/.test(keys)) p.push('the device-only switch key is missing');
            const map = fileDeclaring(files, 'enum ProfileSettingBindings')?.[1] ?? '';
            if (/ihFadeSongButtons/.test(map)) p.push('a device-only switch was bound to the shared registry without a registry entry');
            return p;
        },
        breakIt: (f) => mapFile(f, 'enum ReadingChromeRules', (s) => s.replace('guard enabled, !voiceOverRunning else { reset(at: offset); hidden = false; return false }', 'guard enabled else { return false }')),
    },
    {
        name: 'D-075 Show on TV is always visible; with no TV it explains in two lines and opens pairing; the bar opens the remote and says "Connected" in words',
        check(files) {
            const p = [];
            const btn = structBody(fileDeclaring(files, 'struct ShowOnTVButton')?.[1] ?? '', 'ShowOnTVButton');
            if (/if\s+link\.hasPairedTV/.test(btn)) p.push('the button is hidden until a TV is paired');
            if (!/@AppStorage\(ShowOnTVButton\.showButtonKey\)|@AppStorage\(ShowOnTVButton\.showButtonKey\)/.test(btn)) p.push('no device-only switch to hide the button');
            const ctl = fileDeclaring(files, 'class RemoteLinkController')?.[1] ?? '';
            if (!/if !hasPairedTV \{\s*prompt = \.noTV\s*return\s*\}/.test(ctl)) p.push('no-TV tap does not go straight to the explanation');
            const expl = /noTVExplanation = "([^"]+)"/.exec(ctl)?.[1] ?? '';
            if ((expl.match(/\\n/g) ?? []).length !== 1) p.push('the no-TV explanation is not exactly two lines');
            const prompts = fileDeclaring(files, 'struct RemoteLinkPrompts')?.[1] ?? '';
            if (!/Button\("Pair a TV"\)/.test(prompts) || !/TVRemoteSheet\(rootViewModel: rootViewModel\)/.test(prompts)) p.push('the no-TV question does not open pairing');
            const bar = fileDeclaring(files, 'struct TVNowShowingBar')?.[1] ?? '';
            if (!/isOpeningRemote = true/.test(bar) || !/TVRemoteSheet\(rootViewModel: rootViewModel\)/.test(bar)) p.push('tapping the now-showing bar does not open the full remote');
            if (!/"Connected · /.test(bar)) p.push('"Connected" is not written in words');
            const sets = fileDeclaring(files, 'struct SettingsView')?.[1] ?? '';
            if (!/Toggle\("Show the TV Button on Songs"/.test(sets)) p.push('Settings cannot hide the TV button');
            return p;
        },
        breakIt: (f) => mapFile(f, 'class RemoteLinkController', (s) => s.replace('prompt = .noTV\n            return', 'break')),
    },
    {
        name: 'D-027 the screen stays awake while a song is open; the Mac View menu has bigger, smaller and actual size',
        check(files) {
            const p = [];
            const view = fileDeclaring(files, 'struct SongDetailView\\b: View')?.[1] ?? '';
            if (!/\.keepScreenAwakeWhileOpen\(\)/.test(view)) p.push('the song screen does not keep the screen awake');
            const ka = fileDeclaring(files, 'struct SongKeepAwakeModifier')?.[1] ?? '';
            if (!/KeepAwakeLedger\.shared\.hold\(owner\)/.test(ka) || !/\.onScreenPresence\(of: true\) \{ present in\s*onScreen = present\s*if present \{ sync\(\) \} else \{ KeepAwakeLedger\.shared\.release\(owner\) \}/.test(ka)) p.push('the awake switch is not held and released');
            if (!/scenePhase == \.active/.test(ka) || !/ihContentScopeDidReset/.test(ka)) p.push('the awake switch is not let go on background or sign-out');
            if (!/owner = "song-" \+ UUID\(\)\.uuidString/.test(ka)) p.push('two open song screens would share one awake owner');
            const app = fileDeclaring(files, 'struct IHymnsApp')?.[1] ?? '';
            for (const need of ['Bigger Text', 'Smaller Text', 'Actual Size']) if (!app.includes('Button("' + need + '")')) p.push('the Mac View menu lacks ' + need);
            if (!/IHReadingSize\.bigger\(readingScale\)/.test(app) || !/IHReadingSize\.smaller\(readingScale\)/.test(app)) p.push('the Mac size commands skip the tested clamp');
            if (!/CommandGroup\(after: \.toolbar\)/.test(app)) p.push('the size commands are not in the View menu');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongKeepAwakeModifier', (s) => s.replace('else { KeepAwakeLedger.shared.release(owner) }', '')),
    },
    {
        name: 'D-102 "Keep Screen Awake on a Song" is a device-only Settings switch, on by default, read by the song screen',
        check(files) {
            const p = [];
            const keys = fileDeclaring(files, 'enum IHReadingKeys')?.[1] ?? '';
            if (!/keepAwake = "ihKeepScreenAwakeOnSong"/.test(keys)) p.push('the device-only switch key is missing');
            const ka = fileDeclaring(files, 'struct SongKeepAwakeModifier')?.[1] ?? '';
            if (!/@AppStorage\(IHReadingKeys\.keepAwake\) private var switchOn = true/.test(ka)) p.push('the song screen does not read the switch (on by default)');
            if (!/shouldHold\(switchOn: switchOn/.test(ka)) p.push('the hold ignores the switch');
            const st = fileDeclaring(files, 'struct SettingsView')?.[1] ?? '';
            if (!/Toggle\("Keep Screen Awake on a Song"/.test(st)) p.push('Settings has no switch for keeping the screen awake');
            const map = fileDeclaring(files, 'enum ProfileSettingBindings')?.[1] ?? '';
            if (/ihKeepScreenAwakeOnSong/.test(map)) p.push('a device-only switch was bound to the shared registry without a registry entry');
            const rules = fileDeclaring(files, 'enum SongKeepAwakeRules')?.[1] ?? '';
            if (!/holdsAgainAfterReset/.test(rules) || !/holdsAgainAfterReset/.test(ka)) p.push('a sign-in no longer takes the hold again while the song is on screen');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongKeepAwakeModifier', (s) => s.replace('shouldHold(switchOn: switchOn', 'shouldHold(switchOn: true')),
    },
    {
        name: 'Aa panel details: slider lands on 100%, 44-point size buttons, Voice Control can say "Aa", pinch saves once and a cancelled pinch leaves no stale size',
        check(files) {
            const panel = fileDeclaring(files, 'struct SongReadingOptionsView')?.[1] ?? '';
            const p = [];
            if (!/step: IHReadingSize\.sliderStep/.test(panel)) p.push('the size slider does not use the 0.05 step');
            if ((panel.match(/frame\(minWidth: 44, minHeight: 44\)/g) ?? []).length < 2) p.push('the Smaller / Larger buttons are under 44 points');
            if (!/@GestureState private var magnification/.test(panel) || /@State private var startScale/.test(panel)) p.push('the pinch keeps a start size that a cancelled pinch leaves stale');
            if (/\.onChanged\s*\{[^}]*textScale\s*=/.test(panel)) p.push('the pinch saves the size on every change');
            if (!/\.onEnded\s*\{[^}]*textScale = IHReadingSize\.pinched/.test(panel)) p.push('the pinch does not save the size when it ends');
            const bar = fileDeclaring(files, 'struct SongDetailToolbarContent')?.[1] ?? '';
            if (!/accessibilityInputLabels\(\["Aa"/.test(bar)) p.push('Voice Control cannot say "Aa"');
            return p;
        },
        breakIt: (f) => mapFile(f, 'struct SongReadingOptionsView', (s) => s.replace('step: IHReadingSize.sliderStep', 'step: IHReadingSize.step')),
    },
    {
        name: 'D-104 Mac and iPad show Compare, Share and Save for Offline in the bar (one set of buttons, also used by the menu); iPhone keeps four; both menu items and Save wait for the song to load',
        check(files) {
            const p = [];
            const plan = fileDeclaring(files, 'enum SongButtonPlan')?.[1] ?? '';
            if (!/showsMoreButtons\(on device: Device\) -> Bool \{ device == \.pad \|\| device == \.mac \}/.test(plan)) p.push('the plan is not "Mac and iPad only"');
            const bar = fileDeclaring(files, 'struct SongDetailToolbarContent')?.[1] ?? '';
            if (!/if more\.showsExtrasInBar \{\s*group\(\.medium\) \{ more\.extraButtons \}/.test(bar)) p.push('the bar does not show the extra buttons on large screens');
            const menu = fileDeclaring(files, 'struct SongMoreMenu')?.[1] ?? '';
            if (!/if !showsExtrasInBar \{ extraButtons \}/.test(menu)) p.push('the menu repeats buttons that are already in the bar, or lost them on iPhone');
            if ((menu.match(/\.disabled\(!isLoaded\)/g) ?? []).length < 2) p.push('Compare and Save for Offline do not wait for the song to load');
            const pres = fileDeclaring(files, 'struct SongPresentationMenuItems')?.[1] ?? '';
            if ((pres.match(/\.disabled\(!isLoaded\)/g) ?? []).length < 2) p.push('Show on Screen and Open in New Window do not wait for the song to load');
            const st = fileDeclaring(files, 'struct SettingsView')?.[1] ?? '';
            if (!/#if os\(iOS\)[^#]*Toggle\("Hide Buttons While Reading"/.test(st)) p.push('the hide-buttons switch is shown where it does nothing (Mac, Vision)');
            const kb = fileDeclaring(files, 'enum KeyboardShortcutCatalog')?.[1] ?? '';
            for (const k of ['⌘+', '⌘−', '⌘0']) if (!kb.includes('"' + k + '"')) p.push('the shortcuts list lacks ' + k);
            return p;
        },
        breakIt: (f) => mapFile(f, 'enum SongButtonPlan', (s) => s.replace('device == .pad || device == .mac', 'device == .mac')),
    },
];

/** Replace the source of the file declaring `decl` using `fn`. */
function mapFile(files, decl, fn) {
    const hit = fileDeclaring(files, decl);
    if (!hit) throw new Error('mutation target missing: ' + decl);
    return { ...files, [hit[0]]: fn(hit[1]) };
}

let failures = 0;
const files = load();
console.log('Apple song screen (#2380, #2381)');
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
