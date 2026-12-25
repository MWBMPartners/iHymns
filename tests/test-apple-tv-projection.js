/**
 * tests/test-apple-tv-projection.js - guard for the big-screen lyrics look (#2337, plan L1, D-043)
 *
 * ELI5
 * ----
 * The words on the TV (and a phone's outside screen) must follow a few rules that are easy to break by
 * accident: every animation must respect the "Reduce Motion" switch, no screen file may type its own
 * colours (they all come from the colour file, where a test checks they are easy to read), and the
 * side margin must be the agreed 80 points. This test reads the Swift source (Swift cannot be compiled
 * in this sandbox) and checks all three.
 *
 * Detailed (rules #34 / #35)
 * --------------------------
 * - The files are derived from the tree: every `Projection*.swift` plus `PhonePresentAccessory.swift`
 *   (never a typed list); the colour file is `IHProjectionPalette.swift`.
 * - Comments are stripped first so a comment mentioning `.white` cannot fail the guard.
 * - Reduce Motion: each file that calls `withAnimation(`, `.animation(` or `.transition(` must read
 *   `accessibilityReduceMotion`, and every such call's own text must mention `reduceMotion`.
 * - Colours: no `Color.white`, `.foregroundStyle(.white)`, `Color(red:` and so on in projection files.
 * - Margin: `ProjectionStyle.swift` declares `sideMargin: CGFloat = 80`, and no projection file pads
 *   with a literal number where the style's margin belongs.
 * - Mutation proof: each rule is broken in memory and must go red (run on every execution).
 *
 *   node tests/test-apple-tv-projection.js
 */
import { appSwiftFiles, callArguments, read, stripSwift } from './lib/swift-source.js';

const isProjection = (f) => /\/(Projection[A-Za-z+]*|PhonePresentAccessory)\.swift$/.test(f);
const isPalette = (f) => /\/IHProjectionPalette\.swift$/.test(f);
const ANIMATIONS = ['withAnimation', '.animation', '.transition'];
const COLOUR_NAMES = '(?:white|black|gray|grey|red|green|blue|yellow|orange|purple|pink|cyan|mint|teal|indigo|brown|clear)';

export function check(files) {
    const problems = [];
    const names = Object.keys(files).filter(isProjection);
    if (names.length < 4) problems.push(`only ${names.length} projection files found; the walk is broken`);
    for (const f of names) {
        const code = stripSwift(files[f], { blankStrings: true });
        // Reduce Motion
        const calls = ANIMATIONS.flatMap((n) => callArguments(code, n).map((c) => ({ n, ...c })));
        if (calls.length && !/accessibilityReduceMotion/.test(code)) problems.push(`${f}: animates but never reads accessibilityReduceMotion`);
        for (const c of calls) {
            if (!/reduceMotion/.test(c.args)) problems.push(`${f}: ${c.n}(...) at offset ${c.index} does not depend on reduceMotion`);
        }
        // Fixed colours
        const bad = new RegExp(
            `\\bColor\\.${COLOUR_NAMES}\\b|\\bColor\\(\\s*red:|\\bColor\\(\\s*white:|\\bUIColor\\b|\\bNSColor\\b|` +
            `\\b(?:foregroundStyle|foregroundColor|background|tint|fill|stroke)\\(\\s*\\.${COLOUR_NAMES}\\b|` +
            `\\bColor\\(\\s*"`, 'g');
        for (const m of code.matchAll(bad)) problems.push(`${f}: a colour is typed in the screen file (${m[0].trim()}); take it from IHProjectionPalette / IHColorTokens`);
        // Margins
        if (/\.padding\(\s*(?:\.horizontal\s*,\s*)?\d+\s*\)/.test(code) && /ProjectionCanvasView/.test(f)) {
            problems.push(`${f}: pads the canvas with a literal number; use style.sideMargin / style.verticalMargin`);
        }
    }
    const style = Object.keys(files).find((f) => /\/ProjectionStyle\.swift$/.test(f));
    if (!style) problems.push('ProjectionStyle.swift is missing');
    else if (!/sideMargin:\s*CGFloat\s*=\s*80\b/.test(stripSwift(files[style]))) problems.push('ProjectionStyle.sideMargin default is not 80');
    const canvas = names.find((f) => /ProjectionCanvasView\.swift$/.test(f));
    if (canvas && !/style\.sideMargin/.test(stripSwift(files[canvas]))) problems.push('the canvas does not use style.sideMargin');
    const palette = Object.keys(files).find(isPalette);
    if (!palette) problems.push('IHProjectionPalette.swift (the colour file) is missing');
    else if (!/Color\(red:/.test(files[palette])) problems.push('the colour file holds no colours; they have moved somewhere unchecked');
    return problems;
}

// L3 / N1 (#2339, #2340): the Play/Pause rules and the number pad's safety rule.
export function checkRemoteAndNumber(files) {
    const problems = [];
    const named = (re) => Object.keys(files).find((f) => re.test(f));
    const scene = named(/\/ProjectionSceneView\.swift$/);
    const press = named(/\/TVPlayPausePressView\.swift$/);
    const playPause = named(/\/ProjectionViewModel\+PlayPause\.swift$/);
    const model = named(/\/NumberEntryModel\.swift$/);
    const pad = named(/\/TVNumberPadView\.swift$/);
    const help = named(/\/TVRemoteHelpOverlay\.swift$/);
    for (const [label, f] of [['ProjectionSceneView', scene], ['TVPlayPausePressView', press], ['ProjectionViewModel+PlayPause', playPause],
        ['NumberEntryModel', model], ['TVNumberPadView', pad], ['TVRemoteHelpOverlay', help]]) {
        if (!f) problems.push(`${label}.swift is missing`);
    }
    if (problems.length) return problems;
    // 1. no SwiftUI play/pause command anywhere in the app source (it cannot see a hold)
    // The one exception: the animated opening (D-051, 2.5 s at launch, before any press view exists) lets Play/Pause SKIP
    // it. It only needs a short press, never a hold, and it is gone before the projection screens appear.
    const OPENING_SKIP = /\/IHOpeningView\.swift$/;
    for (const f of Object.keys(files)) {
        if (OPENING_SKIP.test(f)) continue;
        if (/\.onPlayPauseCommand\b/.test(stripSwift(files[f], { blankStrings: true }))) problems.push(`${f}: uses .onPlayPauseCommand; the one press view owns Play/Pause`);
    }
    // 2. a short press must never blank: the only setDisplayState(.blackout) in the rules is in the long branch
    const rules = stripSwift(files[playPause], { blankStrings: true });
    const shortBranch = rules.match(/case \.short:([\s\S]*?)case \.long:/);
    if (!shortBranch) problems.push('ProjectionViewModel+PlayPause: cannot find the short-press branch');
    else if (/\.blackout\s*\)/.test(shortBranch[1].replace(/displayState\s*==\s*\.blackout/g, ''))) problems.push('a short Play/Pause press can blank the screen');
    const longBranch = rules.match(/case \.long:([\s\S]*?)\n        \}/);
    if (!longBranch || !/setDisplayState\(\.blackout\)/.test(longBranch[1])) problems.push('a long Play/Pause press no longer blanks');
    // 3. the scene hands presses to the press view and no longer toggles blackout by itself
    const sceneCode = stripSwift(files[scene], { blankStrings: true });
    if (!/TVPlayPausePressView\(/.test(sceneCode)) problems.push('ProjectionSceneView does not use TVPlayPausePressView');
    if (/setDisplayState\(\s*viewModel\.displayState\s*==\s*\.blackout/.test(sceneCode)) problems.push('ProjectionSceneView still toggles blackout on a press');
    // 4. the press view owns both press types through the tracker
    const pressCode = stripSwift(files[press], { blankStrings: true });
    if (!/PlayPausePressTracker/.test(pressCode)) problems.push('TVPlayPausePressView does not use PlayPausePressTracker (one press must never be both)');
    // 5. number pad safety (rule #57): the model fetches nothing; the pad reads only the held, filtered catalogue
    const FETCH = /\b(apiClient|APIClient|songsIndex|songs_index|songbook_export|search_num|SongData|offlineStore|URLSession|allSongs|unfiltered\w*)\b/;
    for (const f of [model, pad]) {
        const m = stripSwift(files[f], { blankStrings: true }).match(FETCH);
        if (m) problems.push(`${f}: the number pad reaches for songs itself (${m[0]}); it may only search the catalogue it is handed`);
    }
    if (!/CatalogueNumberQuery/.test(stripSwift(files[model]))) problems.push('NumberEntryModel is not built on CatalogueNumberQuery');
    if (!/rootViewModel\.loadedCatalogue/.test(sceneCode)) problems.push('the number pad is not fed from rootViewModel.loadedCatalogue');
    const catFile = Object.keys(files).find((f) => /AppRootViewModel\+LoadedCatalogue\.swift$/.test(f));
    if (!catFile || !/catalogueLoadState/.test(stripSwift(files[catFile]))) problems.push('loadedCatalogue is not read from catalogueLoadState (the scope-filtered catalogue)');
    if (!/Button\("Number"\)/.test(stripSwift(files[scene]))) problems.push('the control strip has no "Number" button');
    // 6. Settings rows (H1 #2343, L3 #2339): "This is my own TV" and "Show remote help" must stay reachable
    const settingsF = named(/\/TVSettingsRemoteView\.swift$/);
    const settingsCode = settingsF ? stripSwift(files[settingsF]) : '';
    if (!settingsF) problems.push('TVSettingsRemoteView.swift is missing');
    else {
        if (!/TVOwnTVToggleRow\(\)/.test(settingsCode)) problems.push('Settings has no "This is my own TV" row (TVOwnTVToggleRow)');
        if (!/TVRemoteHelpStore\(\)\.requestShow\(\)/.test(settingsCode)) problems.push('Settings has no "Show remote help" button calling TVRemoteHelpStore().requestShow()');
    }
    return problems;
}

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));

if (process.argv[1] && process.argv[1].endsWith('test-apple-tv-projection.js')) {
    const real = load();
    let failures = 0;
    const say = (ok, m) => { if (!ok) failures++; console.log((ok ? '  ok  ' : '  FAIL ') + m); };
    const found = check(real);
    say(found.length === 0, 'projection files obey Reduce Motion, take colours from the colour file and use the 80-point margin');
    found.forEach((p) => say(false, p));

    const canvas = Object.keys(real).find((f) => /ProjectionCanvasView\.swift$/.test(f));
    const style = Object.keys(real).find((f) => /ProjectionStyle\.swift$/.test(f));
    const mut = (f, fn) => ({ ...real, [f]: fn(real[f]) });
    const mutations = [
        ['animation ignoring Reduce Motion', mut(canvas, (s) => s + '\nfunc f() { withAnimation(.easeIn) { } }\n'), /does not depend on reduceMotion/],
        ['a typed white', mut(canvas, (s) => s + '\nlet c = Color.white\n'), /colour is typed/],
        ['a typed foregroundStyle(.black)', mut(canvas, (s) => s + '\nlet v = Text("a").foregroundStyle(.black)\n'), /colour is typed/],
        ['margin changed to 60', mut(style, (s) => s.replace('sideMargin: CGFloat = 80', 'sideMargin: CGFloat = 60')), /not 80/],
        ['literal padding', mut(canvas, (s) => s.replace('.padding(.horizontal, style.sideMargin)', '.padding(.horizontal, 60)')), /literal number|style\.sideMargin/],
        ['reduce-motion flag never read', mut(canvas, (s) => s.replace('@Environment(\\.accessibilityReduceMotion)', '// removed')), /never reads accessibilityReduceMotion|does not depend/],
    ];
    for (const [name, files, expect] of mutations) say(check(files).some((p) => expect.test(p)), `mutation caught: ${name}`);
    // narrowness: a comment mentioning the forbidden things must not fail
    say(check(mut(canvas, (s) => s + '\n// Color.white withAnimation(.easeIn)\n')).length === 0, 'a comment mentioning them is ignored');
    const rn = checkRemoteAndNumber(real);
    say(rn.length === 0, 'Play/Pause rules, the press view and the number pad safety rule hold');
    rn.forEach((p) => say(false, p));
    const f = (re) => Object.keys(real).find((x) => re.test(x));
    const sceneF = f(/ProjectionSceneView\.swift$/), ppF = f(/ViewModel\+PlayPause\.swift$/), modelF = f(/NumberEntryModel\.swift$/), padF = f(/TVNumberPadView\.swift$/), pressF = f(/TVPlayPausePressView\.swift$/);
    const m2 = (file, fn) => ({ ...real, [file]: fn(real[file]) });
    const mutations2 = [
        ['.onPlayPauseCommand back', m2(sceneF, (s) => s.replace('.onTapGesture', '.onPlayPauseCommand { }\n        .onTapGesture')), /onPlayPauseCommand/],
        ['short press blanks', m2(ppF, (s) => s.replace('if let advance { advance() } else { nextComponent() }', 'setDisplayState(.blackout)')), /short Play\/Pause press can blank/],
        ['long press stops blanking', m2(ppF, (s) => s.replace(/(case \.long:[\s\S]*?)setDisplayState\(\.blackout\)/, '$1setDisplayState(.lyrics)')), /long Play\/Pause press no longer blanks/],
        ['scene toggles blackout itself', m2(sceneF, (s) => s + '\nfunc t() { setDisplayState(viewModel.displayState == .blackout ? .lyrics : .blackout) }\n'), /still toggles blackout/],
        ['press view without tracker', m2(pressF, (s) => s.replaceAll('PlayPausePressTracker', 'Other')), /one press must never be both/],
        ['model fetches songs', m2(modelF, (s) => s + '\nlet x = apiClient.songsIndex\n'), /reaches for songs itself/],
        ['pad uses an unfiltered list', m2(padF, (s) => s + '\nlet y = allSongs\n'), /reaches for songs itself/],
        ['pad fed from elsewhere', m2(sceneF, (s) => s.replace('rootViewModel.loadedCatalogue', 'rootViewModel.filteredSongs')), /not fed from rootViewModel.loadedCatalogue/],
        ['own-TV row removed', m2(f(/TVSettingsRemoteView\.swift$/), (s) => s.replace('TVOwnTVToggleRow()', 'EmptyView()')), /own TV/],
        ['remote help button removed', m2(f(/TVSettingsRemoteView\.swift$/), (s) => s.replace('TVRemoteHelpStore().requestShow()', '()')), /Show remote help/],
        ['strip button removed', m2(sceneF, (s) => s.replace('Button("Number")', 'Button("Num")')), /no "Number" button/],
    ];
    for (const [name, files, expect] of mutations2) say(checkRemoteAndNumber(files).some((p) => expect.test(p)), `mutation caught: ${name}`);
    console.log(failures ? `\n${failures} failed` : '\nall passed');
    process.exit(failures ? 1 : 0);
}
