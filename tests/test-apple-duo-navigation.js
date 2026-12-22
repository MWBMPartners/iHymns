/**
 * tests/test-apple-duo-navigation.js - the iPhone/iPad shell keeps your place (#2283)
 *
 * ELI5
 * ----
 * The song you are reading must survive an iPhone Duo being opened or closed, and a link to one song
 * must open it in place, and a song you TAPPED in a list must be kept the same way (D-023). This guard
 * reads the Swift source and fails if the wiring that does that is unplugged: the song side of each
 * list section is rooted on the section's selection and bound to the saved path, the split view's
 * compact column is bound to the saved one, every link in a list-column screen goes through
 * `IHSectionLink` (a bare NavigationLink there lets the system swap the song side without telling
 * the app), the place is saved with `@SceneStorage`, a song link goes through `show`, the
 * now-playing bar owns no sheet (one app-wide sheet exists), and the bottom bars stay a safe-area strip.
 * The list-column screens are DERIVED from the tree, not typed here.
 *
 * Source is read from the tree with comments and strings removed (rule #34). Self-tested below.
 * Usage: node tests/test-apple-duo-navigation.js
 */
import { read, stripSwift, selfTest, swiftFiles } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, cond) { if (cond) { console.log('  PASS  ' + name); } else { failures++; console.log('  FAIL  ' + name); } }

const base = 'appApple/Packages/iHymnsKit/Sources/IHFeatures/';

/** The text between the braces that follow the first match of `startRe` (balanced), or '' if none. */
function braceBlock(src, startRe) {
    const m = startRe.exec(src);
    if (!m) return '';
    const i = src.indexOf('{', m.index + m[0].length - 1);
    if (i < 0) return '';
    let depth = 0;
    for (let j = i; j < src.length; j++) {
        if (src[j] === '{') depth++;
        else if (src[j] === '}' && --depth === 0) return src.slice(i + 1, j);
    }
    return '';
}

/** Removes `#if os(tvOS) ... #else|#endif` branches (Apple TV has no split view shell). */
function withoutTvOS(src) {
    return src.replace(/#if os\(tvOS\)[^]*?(?:#else|#endif)/g, '');
}

// The song side is the `detail:` closure of the list-and-song split view, and ONLY that closure is checked
// (an earlier version searched the whole file, so a NavigationStack elsewhere in it satisfied the rule even
// with the song side unbound).
const splitBlock = (shell) => braceBlock(shell, /struct ListAndSongSplit\b[^{]*\{/);
const songSide = (shell) => braceBlock(splitBlock(shell), /detail:\s*\{/);

/** The list-column screens, derived: the sections that have a list and a song side, mapped to their root views. */
function listColumnFiles(paths, shell) {
    const sections = (/var hasListAndSongSplit: Bool\s*\{\s*switch self\s*\{\s*case ([^:]+):\s*true/.exec(paths) || [, ''])[1]
        .split(',').map((x) => x.trim().replace(/^\./, '')).filter(Boolean);
    const files = [];
    for (const section of sections) {
        const view = new RegExp('case \\.' + section + ':\\s*([A-Za-z]+)\\(').exec(shell);
        if (!view) continue;
        const decl = new RegExp('struct ' + view[1] + '\\b');
        const file = swiftFiles().find((f) => f.includes('/Sources/IHFeatures/') && !f.includes('/Tests/') && decl.test(read(f)));
        if (file) files.push([section, view[1], file]);
    }
    return files;
}

const rules = (shell, root, bar, paths, listFiles) => {
    const side = songSide(shell);
    const stack = braceBlock(side, /NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{/);
    const split = splitBlock(shell);
    return [
        ['the song side of a list section is a NavigationStack bound to the saved path', stack !== ''],
        ['that stack registers the section destinations', /ihSectionDestinations\(/.test(stack)],
        ['the sidebar toggle of the list column is removed (one sidebar button)', /toolbar\(removing:\s*\.sidebarToggle\)/.test(shell)],
        ['a song deep link opens through `show` (the same call a tap uses)', /navigationState\.show\(\.song\(songId\),\s*in:\s*section\)/.test(root)],
        ['the bottom bars are a safe-area strip, not the tab accessory', /safeAreaInset\(edge:\s*\.bottom\)/.test(shell) && !/tabViewBottomAccessory/.test(shell)],
        ['the now-playing bar owns no sheet', bar !== '' && !/\.sheet\(/.test(bar)],
        ['one app-wide now-playing song sheet exists in the root container', /\.sheet\(isPresented:\s*\$nowPlayingViewModel\.isPresentingSongDetail\)/.test(root)],
        ['the reading spread is per section and needs a song (no app-wide flag)', !/isSpreadReading/.test(shell) && /navigationState\.isSpread\(in:\s*section\)/.test(shell)],
        ['a screen leaving the song side ends that section\'s spread', /setSpread\(false,\s*in:\s*section\)/.test(shell)],
        ['the song side is rooted on the section\'s selection', /SectionRouteRoot\(route:\s*navigationState\.selection\[section\]/.test(stack)],
        ['the split view binds preferredCompactColumn to the saved compact column', /preferredCompactColumn:\s*navigationState\.compactColumnBinding\(for:\s*section\)/.test(split)],
        ['the list column is given the section list context (so IHSectionLink records the pick)', /sectionListContext/.test(split)],
        ['the place is saved with @SceneStorage and restored', /@SceneStorage\(/.test(shell) && /restore\(into:\s*navigationState\)/.test(shell)],
        ['sign-out clears personal routes from the place', /clearPersonal\(in:\s*navigationState\)/.test(shell)],
        ['the list-column screens were found in the tree', listFiles.length >= 5],
        ...listFiles.map(([section, view, , src]) => ['list-column screen ' + view + ' (' + section + '): no bare NavigationLink(value:) or NavigationLink { }',
            !/NavigationLink\s*\(\s*value:/.test(withoutTvOS(src)) && !/NavigationLink\s*\{/.test(withoutTvOS(src))]),
        ...listFiles.map(([section, view, , src]) => ['list-column screen ' + view + ' (' + section + '): registers no destination of its own except through ihStandaloneDestination',
            !/\.navigationDestination\(for:/.test(withoutTvOS(src))]),
    ];
};
const load = (f) => stripSwift(read(base + f));
const shellSrc = load('AdaptiveTabShell.swift');
const rootSrc = load('RootContainerView.swift');
const barSrc = load('NowPlayingBar.swift');
const pathsSrc = load('AppNavigationState+Paths.swift');
const listFiles = listColumnFiles(pathsSrc, shellSrc).map(([s, v, f]) => [s, v, f, stripSwift(read(f))]);
const good = rules(shellSrc, rootSrc, barSrc, pathsSrc, listFiles);
good.forEach(([n, c]) => check(n, c));
check('the five list sections are derived (home, songbooks, search, favorites, setlists)', JSON.stringify(listFiles.map((x) => x[0])) === JSON.stringify(['home', 'songbooks', 'search', 'favorites', 'setlists']));

// Mutation proof on the REAL source: each edit below breaks exactly the rules named, so none can be green by accident.
const swapFile = (name, from, to) => listFiles.map((x) => (x[1] === name ? [x[0], x[1], x[2], x[3].replace(from, to)] : x));
const mutations = [
    ['song side unbound while another bound stack exists elsewhere in the file', [0, 1, 9], shellSrc.replace(/NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{\s*SectionRouteRoot/, 'NavigationStack { SectionRouteRoot'), rootSrc, barSrc, listFiles],
    ['section destinations dropped from the song side', [1], shellSrc.replace(/\.ihSectionDestinations\(rootViewModel: viewModel\)/, ''), rootSrc, barSrc, listFiles],
    ['sidebar toggle kept', [2], shellSrc.replace(/\.toolbar\(removing:\s*\.sidebarToggle\)/, ''), rootSrc, barSrc, listFiles],
    ['deep link no longer uses show', [3], shellSrc, rootSrc.replace('navigationState.show(.song(songId), in: section)', 'presented = songId'), barSrc, listFiles],
    ['tab accessory returns', [4], shellSrc + ' .tabViewBottomAccessory { }', rootSrc, barSrc, listFiles],
    ['now-playing bar owns a sheet', [5], shellSrc, rootSrc, barSrc + ' .sheet(isPresented: x) {}', listFiles],
    ['the app-wide sheet removed', [6], shellSrc, rootSrc.replace('$nowPlayingViewModel.isPresentingSongDetail', '$other'), barSrc, listFiles],
    ['app-wide spread flag back', [7], shellSrc.replace('navigationState.isSpread(in: section)', 'navigationState.isSpreadReading'), rootSrc, barSrc, listFiles],
    ['spread never ends', [8], shellSrc.replace('setSpread(false, in: section)', ''), rootSrc, barSrc, listFiles],
    ['song side not rooted on the selection', [9], shellSrc.replace('SectionRouteRoot(route: navigationState.selection[section]', 'SectionRouteRoot(route: nil'), rootSrc, barSrc, listFiles],
    ['compact column not bound', [10], shellSrc.replace('preferredCompactColumn: navigationState.compactColumnBinding(for: section)', 'preferredCompactColumn: .constant(.sidebar)'), rootSrc, barSrc, listFiles],
    ['list context not given to the list column', [11], shellSrc.replace(/\.environment\(\\\.sectionListContext[^\n]*/, ''), rootSrc, barSrc, listFiles],
    ['scene storage removed', [12], shellSrc.replace('@SceneStorage(', '@State('), rootSrc, barSrc, listFiles],
    ['sign-out clearing removed', [13], shellSrc.replace('clearPersonal(in: navigationState)', ''), rootSrc, barSrc, listFiles],
    ['a list screen goes back to a bare NavigationLink(value:)', [15], shellSrc, rootSrc, barSrc, swapFile('CatalogueListView', 'IHSectionLink(', 'NavigationLink(value: x) { } IHSectionLink(')],
    ['a list screen registers its own destination', [20], shellSrc, rootSrc, barSrc, swapFile('HomeView', 'ihStandaloneDestination(', 'navigationDestination(')],
];
for (const [name, expected, sh, ro, ba, lf] of mutations) {
    const failed = rules(sh, ro, ba, pathsSrc, lf).flatMap(([, c], i) => (c ? [] : [i]));
    // The two last mutations hit one screen: compare by "some expected index of that kind failed" instead of an exact list.
    const exact = expected[0] < 15;
    const ok = exact ? JSON.stringify(failed) === JSON.stringify(expected)
        : failed.length === 1 && failed[0] >= 15;
    check('mutation: ' + name + ' -> breaks ' + (exact ? 'rule ' + expected.map((i) => i + 1).join('+') : 'exactly one list-screen rule'), ok);
}
// Self-test: the rules must fail on a broken sample.
const broken = rules('TabView { Text("x") }.tabViewBottomAccessory { }', '', '.sheet(isPresented: x) {}', '', []);
check('self-test: every rule fails on a broken sample', broken.every(([, c]) => !c));
if (failures) { console.log(failures + ' failed'); process.exit(1); }
console.log('OK');
