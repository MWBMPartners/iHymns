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

/** Every source file that uses the section links or the section list (list-column screens AND the subviews they host). */
function linkUserFiles(includeStandalone = false) {
    return swiftFiles()
        .filter((f) => f.includes('/Sources/IHFeatures/') && !f.includes('/Tests/') && !/SectionLink\.swift$/.test(f))
        .map((f) => [f, stripSwift(read(f))])
        .filter(([, src]) => (includeStandalone ? /\bIHSection(Link|DestinationLink|List)\b|ihStandaloneDestination\(/ : /\bIHSection(Link|DestinationLink|List)\b/).test(src));
}

/** The heads (text up to the opening brace) of every `IHSectionLink(` that sits inside an `IHSectionList(` block. */
function linkHeadsInsideLists(src) {
    const heads = [];
    const re = /IHSectionList\([^{]*\)\s*\{/g;
    let m;
    while ((m = re.exec(src))) {
        const block = braceBlock(src.slice(m.index), /IHSectionList\([^{]*\)\s*\{/);
        const linkRe = /IHSectionLink\(([^{]*)\{/g;
        let l;
        while ((l = linkRe.exec(block))) heads.push(l[1]);
    }
    return heads;
}

/** For the sheet rule: every `.sheet(` in a file that shows song links must scope its content. */
function sheetCounts(src) {
    return [(src.match(/\.sheet\(/g) || []).length, (src.match(/\.ihSheetScope\(\)/g) || []).length];
}

const rules = (shell, root, bar, paths, listFiles, users = [], sectionLink = '', sheetUsers = []) => {
    const side = songSide(shell);
    const stack = braceBlock(side, /NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{/);
    const split = splitBlock(shell);
    return [
        ['the song side of a list section is a NavigationStack bound to the saved path', stack !== ''],
        ['that stack registers the section destinations', /ihSectionDestinations\(/.test(stack)],
        ['the sidebar toggle of the list column is removed (one sidebar button)', /toolbar\(removing:\s*\.sidebarToggle\)/.test(shell)],
        ['a song deep link opens through `show` (the same call a tap uses)', /navigationState\.openSong\(songId\)/.test(root) && /func openSong[\s\S]*?show\(\.song\(songId\),\s*in:/.test(paths)],
        ['the bottom bars are a safe-area strip, not the tab accessory', /safeAreaInset\(edge:\s*\.bottom\)/.test(shell) && !/tabViewBottomAccessory/.test(shell)],
        ['the now-playing bar owns no sheet', bar !== '' && !/\.sheet\(/.test(bar)],
        ['one app-wide now-playing song sheet exists in the root container', /\.sheet\(isPresented:\s*\$nowPlayingViewModel\.isPresentingSongDetail\)/.test(root)],
        ['the reading spread is per section and needs a song (no app-wide flag)', !/isSpreadReading/.test(shell) && /navigationState\.isSpread\(in:\s*section\)/.test(shell)],
        ['a screen leaving the song side ends that section\'s spread', /setSpread\(false,\s*in:\s*section\)/.test(shell)],
        ['the song side is rooted on the section\'s selection', /SectionRouteRoot\(route:\s*navigationState\.selection\[section\]/.test(stack)],
        ['the split view binds preferredCompactColumn to the saved compact column', /preferredCompactColumn:\s*navigationState\.compactColumnBinding\(for:\s*section/.test(split)],
        ['the list column is given the section list context (so IHSectionLink records the pick)', /sectionListContext/.test(split)],
        ['the place is saved with @SceneStorage and restored', /@SceneStorage\(/.test(shell) && /restore\(into:\s*navigationState\)/.test(shell)],
        ['sign-out clears personal routes from the place', /clearPersonal\(in:\s*navigationState\)/.test(shell)],
        ['the song side is re-created when the pick changes (.id on the selection, on the STACK and not on its root page, #2403 S-A)', /\.id\(navigationState\.selection\[section\]\)/.test(split) && !/\.id\(navigationState\.selection\[section\]\)/.test(stack)],
        ['Back clears the pick only for a COLLAPSED split view (shell passes the size class, state checks it)', /isCollapsed:\s*horizontalSizeClass\s*==\s*\.compact/.test(split) && /if isCollapsed\s*\{\s*self\.clearSelection/.test(paths)],
        ['the place is saved after a pause, not on every pass, and when the app leaves the foreground', /scheduleSave\(\)/.test(shell) && /Task\.sleep\(/.test(shell) && /scenePhase/.test(shell) && !/onChange\(of:\s*SavedPlace\.capture/.test(shell)],
        ['personal places are reconciled after the saved sign-in is known (signed out clears, signed in prunes)', /hasFinishedSessionRestore/.test(shell) && /clearPersonal\(in:/.test(shell) && /pruneSetlists\(in:/.test(shell) && /PersonalPlaceInputs/.test(shell)],
        ['a sheet scope resets the shell, list context and song-side section', /func ihSheetScope\(\)/.test(sectionLink) && /isInAdaptiveShell,\s*false/.test(sectionLink) && /sectionListContext,\s*nil/.test(sectionLink) && /songSideSection,\s*nil/.test(sectionLink)],
        ...sheetUsers.filter(([f, src]) => /\.sheet\(/.test(src) && /\bIHSection(Link|DestinationLink|List)\b|SongSummaryRow\(|SongRow\(/.test(src)).map(([f, src]) => ['every sheet in ' + f.split('/').pop() + ' scopes its content (ihSheetScope)', sheetCounts(src)[1] >= sheetCounts(src)[0]]),
        ['the list-column screens were found in the tree', listFiles.length >= 5],
        ...users.map(([f, src]) => ['link user ' + f.split('/').pop() + ': no bare NavigationLink(value:) / NavigationLink { } outside tvOS', !/NavigationLink\s*\(\s*value:/.test(withoutTvOS(src)) && !/NavigationLink\s*\{/.test(withoutTvOS(src))]),
        ...users.map(([f, src]) => ['link user ' + f.split('/').pop() + ': no bare List( / List { (rows go through IHSectionList)', !/\bList\s*[({]/.test(withoutTvOS(src).replace(/IHSectionList/g, ''))]),
        ...users.map(([f, src]) => ['link user ' + f.split('/').pop() + ': a `kind: .row` link exists only inside IHSectionList, and every link in IHSectionList is `.row`',
            (!/kind:\s*\.row/.test(src) || /IHSectionList\(/.test(src)) && linkHeadsInsideLists(src).every((h) => /kind:\s*\.row/.test(h))]),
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
const users = linkUserFiles();
const sheetUsers = linkUserFiles(true);
const sectionLinkSrc = load('SectionLink.swift');
const good = rules(shellSrc, rootSrc, barSrc, pathsSrc, listFiles, users, sectionLinkSrc, sheetUsers);
good.forEach(([n, c]) => check(n, c));
check('the six list sections are derived (home, search, number, songbooks, library, shuffle)', JSON.stringify(listFiles.map((x) => x[0])) === JSON.stringify(['home', 'search', 'number', 'songbooks', 'library', 'shuffle']));

// Mutation proof on the REAL source: each edit below must break EXACTLY the rules named (by words in the rule's
// name), so none can be green by accident and none breaks something it should not. Matching is by name, not by
// position, so adding a rule never silently shifts what a mutation is checked against.
const swapFile = (name, from, to) => listFiles.map((x) => (x[1] === name ? [x[0], x[1], x[2], x[3].replace(from, to)] : x));
const swapUser = (file, from, to, from_ = users) => from_.map(([f, src]) => (f.endsWith('/' + file) ? [f, src.replace(from, to)] : [f, src]));
const M = (name, expected, o = {}) => ({ name, expected, shell: o.shell ?? shellSrc, root: o.root ?? rootSrc, bar: o.bar ?? barSrc, paths: o.paths ?? pathsSrc, lf: o.lf ?? listFiles, us: o.us ?? users, sl: o.sl ?? sectionLinkSrc, su: o.su ?? sheetUsers });
const mutations = [
    M('song side unbound while another bound stack exists elsewhere in the file', ['song side of a list section is a NavigationStack', 'registers the section destinations', 'rooted on the section\'s selection'], { shell: shellSrc.replace(/NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{\s*SectionRouteRoot/, 'NavigationStack { SectionRouteRoot') }),
    M('section destinations dropped from the song side', ['registers the section destinations'], { shell: shellSrc.replace(/\.ihSectionDestinations\(rootViewModel: viewModel\)/, '') }),
    M('sidebar toggle kept', ['sidebar toggle'], { shell: shellSrc.replace(/\.toolbar\(removing:\s*\.sidebarToggle\)/, '') }),
    M('deep link no longer uses show', ['deep link opens through `show`'], { root: rootSrc.replace('navigationState.openSong(songId)', 'presented = songId') }),
    M('tab accessory returns', ['safe-area strip'], { shell: shellSrc + ' .tabViewBottomAccessory { }' }),
    M('now-playing bar owns a sheet', ['now-playing bar owns no sheet'], { bar: barSrc + ' .sheet(isPresented: x) {}' }),
    M('the app-wide sheet removed', ['app-wide now-playing song sheet'], { root: rootSrc.replace('$nowPlayingViewModel.isPresentingSongDetail', '$other') }),
    M('app-wide spread flag back', ['reading spread is per section'], { shell: shellSrc.replace('navigationState.isSpread(in: section)', 'navigationState.isSpreadReading') }),
    M('spread never ends', ['leaving the song side ends'], { shell: shellSrc.replace('setSpread(false, in: section)', '') }),
    M('song side not rooted on the selection', ['rooted on the section\'s selection'], { shell: shellSrc.replace('SectionRouteRoot(route: navigationState.selection[section]', 'SectionRouteRoot(route: nil') }),
    M('the pick mark moved back onto the root page (second song fails to load)', ['created when the pick changes'], { shell: shellSrc.replace('.id(navigationState.selection[section])', '').replace('SectionRouteRoot(route: navigationState.selection[section], rootViewModel: viewModel)', 'SectionRouteRoot(route: navigationState.selection[section], rootViewModel: viewModel).id(navigationState.selection[section])') }),
    M('song side no longer re-created on a new pick', ['created when the pick changes'], { shell: shellSrc.replace('.id(navigationState.selection[section])', '') }),
    M('compact column not bound', ['binds preferredCompactColumn', 'COLLAPSED split view'], { shell: shellSrc.replace('preferredCompactColumn: navigationState.compactColumnBinding(for: section, isCollapsed: horizontalSizeClass == .compact)', 'preferredCompactColumn: .constant(.sidebar)') }),
    M('Back clears the pick on an open phone again', ['COLLAPSED split view'], { paths: pathsSrc.replace('if isCollapsed { self.clearSelection', 'if true { self.clearSelection') }),
    M('shell stops passing the size class', ['COLLAPSED split view'], { shell: shellSrc.replace('isCollapsed: horizontalSizeClass == .compact', 'isCollapsed: true') }),
    M('list context not given to the list column', ['list column is given the section list context'], { shell: shellSrc.replace(/\.environment\(\\\.sectionListContext[^\n]*/, '') }),
    M('scene storage removed', ['@SceneStorage'], { shell: shellSrc.replace('@SceneStorage(', '@State(') }),
    M('place saved on every pass again', ['saved after a pause'], { shell: shellSrc.replace('.onChange(of: "\\(navigationState.selectedSection.rawValue)', '.onChange(of: SavedPlace.capture(from: navigationState)') }),
    M('sign-out clearing removed', ['sign-out clears personal routes', 'personal places are reconciled'], { shell: shellSrc.replace(/clearPersonal\(in:\s*navigationState\)/g, '') }),
    M('set list pruning removed', ['personal places are reconciled'], { shell: shellSrc.replace(/pruneSetlists\(in:[^)]*\)/, '') }),
    M('sheet scope stops resetting the shell flag', ['sheet scope resets'], { sl: sectionLinkSrc.replace('isInAdaptiveShell, false', 'isInAdaptiveShell, true') }),
    M('a sheet loses its scope (Set list detail)', ['every sheet in SetlistDetailView.swift'], { su: swapUser('SetlistDetailView.swift', '.ihSheetScope()', '', sheetUsers) }),
    M('a list screen goes back to a bare NavigationLink(value:)', ['link user CatalogueListView.swift: no bare NavigationLink'], { us: swapUser('CatalogueListView.swift', 'IHSectionLink(', 'NavigationLink(value: x) { } IHSectionLink(') }),
    M('a list screen swaps IHSectionList( back to List(', ['link user CatalogueListView.swift: no bare List', 'link user CatalogueListView.swift: a `kind: .row`'], { us: swapUser('CatalogueListView.swift', 'IHSectionList(', 'List(') }),
    M('a row link becomes a card link inside the list', ['link user CatalogueListView.swift: a `kind: .row`'], { us: swapUser('CatalogueListView.swift', 'kind: .row', 'kind: .card') }),
    M('a hosted subview (related songs shelf) uses a bare NavigationLink', ['link user RelatedSongsShelfView.swift: no bare NavigationLink'], { us: swapUser('RelatedSongsShelfView.swift', 'IHSectionLink(', 'NavigationLink(value: x) { } IHSectionLink(') }),
    M('a list screen registers its own destination', ['list-column screen HomeView (home): registers no destination'], { lf: swapFile('HomeView', 'ihStandaloneDestination(', 'navigationDestination(') }),
];
for (const m of mutations) {
    const failed = rules(m.shell, m.root, m.bar, m.paths, m.lf, m.us, m.sl, m.su).filter(([, c]) => !c).map(([n]) => n);
    const ok = failed.length === m.expected.length && m.expected.every((e) => failed.some((n) => n.includes(e)));
    if (!ok) console.log('      failed rules: ' + JSON.stringify(failed));
    check('mutation: ' + m.name + ' -> breaks ' + m.expected.length + ' named rule(s)', ok);
}
// Self-test: the rules must fail on a broken sample.
const broken = rules('TabView { Text("x") }.tabViewBottomAccessory { }', '', '.sheet(isPresented: x) {}', '', []);
check('self-test: every rule fails on a broken sample', broken.every(([, c]) => !c));
if (failures) { console.log(failures + ' failed'); process.exit(1); }
console.log('OK');
