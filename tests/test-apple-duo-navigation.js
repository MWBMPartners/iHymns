/**
 * tests/test-apple-duo-navigation.js - the iPhone/iPad shell keeps your place (#2283)
 *
 * ELI5
 * ----
 * The song you are reading must survive an iPhone Duo being opened or closed, and a link to one song
 * must open it in place. This guard reads the Swift source and fails if the wiring that does that is
 * unplugged: the song side of each list section must be bound to the saved navigation path, a song
 * link must go through that path, the now-playing bar must not own its own sheet (the shared accessory
 * can draw it twice), and the bottom bars must stay a safe-area strip (the tab view's own accessory
 * was checked on the Duo simulator and is not drawn beside the vertical tab strip).
 *
 * Source is read from the tree with comments and strings removed (rule #34). Self-tested below.
 * Usage: node tests/test-apple-duo-navigation.js
 */
import { read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, cond) { if (cond) { console.log('  PASS  ' + name); } else { failures++; console.log('  FAIL  ' + name); } }

const base = 'appApple/Packages/iHymnsKit/Sources/IHFeatures/';

/** The text between the braces that follow the first match of `startRe` (balanced), or '' if none. */
function braceBlock(src, startRe) {
    const m = startRe.exec(src);
    if (!m) return '';
    let i = src.indexOf('{', m.index + m[0].length - 1);
    if (i < 0) return '';
    let depth = 0;
    for (let j = i; j < src.length; j++) {
        if (src[j] === '{') depth++;
        else if (src[j] === '}' && --depth === 0) return src.slice(i + 1, j);
    }
    return '';
}

// The song side is the `detail:` closure of the list-and-song split view, and ONLY that closure is checked
// (an earlier version searched the whole file, so a NavigationStack elsewhere in it satisfied the rule even
// with the song side unbound).
const songSide = (shell) => braceBlock(braceBlock(shell, /struct ListAndSongSplit\b[^{]*\{/) , /detail:\s*\{/);
const rules = (shell, root, bar) => {
    const side = songSide(shell);
    const stack = braceBlock(side, /NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{/);
    return [
        ['the song side of a list section is a NavigationStack bound to the saved path', stack !== ''],
        ['that stack registers the section destinations', /ihSectionDestinations\(/.test(stack)],
        ['the sidebar toggle of the list column is removed (one sidebar button)', /toolbar\(removing:\s*\.sidebarToggle\)/.test(shell)],
        ['a song deep link opens through the saved path', /navigationState\.open\(songId,\s*in:\s*section\)/.test(root) && /popToRoot\(section\)/.test(root)],
        ['the bottom bars are a safe-area strip, not the tab accessory', /safeAreaInset\(edge:\s*\.bottom\)/.test(shell) && !/tabViewBottomAccessory/.test(shell)],
        ['the now-playing bar owns no sheet', bar !== '' && !/\.sheet\(/.test(bar)],
        ['one app-wide now-playing song sheet exists in the root container', /\.sheet\(isPresented:\s*\$nowPlayingViewModel\.isPresentingSongDetail\)/.test(root)],
        ['the reading spread is per section and needs a song (no app-wide flag)', !/isSpreadReading/.test(shell) && /navigationState\.isSpread\(in:\s*section\)/.test(shell)],
        ['a screen leaving the song side ends that section\'s spread', /setSpread\(false,\s*in:\s*section\)/.test(shell)],
    ];
};
const load = (f) => stripSwift(read(base + f));
const shellSrc = load('AdaptiveTabShell.swift');
const rootSrc = load('RootContainerView.swift');
const barSrc = load('NowPlayingBar.swift');
const good = rules(shellSrc, rootSrc, barSrc);
good.forEach(([n, c]) => check(n, c));

// Mutation proof on the REAL source: each edit below breaks exactly the rule named, so no rule can be green by accident.
const mutations = [
    ['song side unbound while another bound stack exists elsewhere in the file', 0,
        shellSrc.replace(/NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{\s*ContentUnavailableView/, 'NavigationStack { ContentUnavailableView'), rootSrc, barSrc],
    ['section destinations dropped from the song side', 1, shellSrc.replace(/\.ihSectionDestinations\(rootViewModel: viewModel\)\s*\}\s*\.environment/, '}.environment'), rootSrc, barSrc],
    ['sidebar toggle kept', 2, shellSrc.replace(/\.toolbar\(removing:\s*\.sidebarToggle\)/, ''), rootSrc, barSrc],
    ['deep link no longer goes through the path', 3, shellSrc, rootSrc.replace('navigationState.open(songId, in: section)', 'presented = songId'), barSrc],
    ['tab accessory returns', 4, shellSrc + ' .tabViewBottomAccessory { }', rootSrc, barSrc],
    ['now-playing bar owns a sheet', 5, shellSrc, rootSrc, barSrc + ' .sheet(isPresented: x) {}'],
    ['the app-wide sheet removed', 6, shellSrc, rootSrc.replace('$nowPlayingViewModel.isPresentingSongDetail', '$other'), barSrc],
    ['app-wide spread flag back', 7, shellSrc.replace('navigationState.isSpread(in: section)', 'navigationState.isSpreadReading'), rootSrc, barSrc],
    ['spread never ends', 8, shellSrc.replace('setSpread(false, in: section)', ''), rootSrc, barSrc],
];
for (const [name, idx, sh, ro, ba] of mutations) {
    const failed = rules(sh, ro, ba).flatMap(([, c], i) => (c ? [] : [i]));
    // Rule 1 failing also empties the stack text rule 2 reads; every other mutation must break only its own rule.
    const expected = idx === 0 ? [0, 1] : [idx];
    check('mutation: ' + name + ' -> rule ' + (idx + 1) + ' fails', JSON.stringify(failed) === JSON.stringify(expected));
}
// Self-test: the rules must fail on a broken sample.
const broken = rules('TabView { Text("x") }.tabViewBottomAccessory { }', '', '.sheet(isPresented: x) {}');
check('self-test: every rule fails on a broken sample', broken.every(([, c]) => !c));
if (failures) { console.log(failures + ' failed'); process.exit(1); }
console.log('OK');
