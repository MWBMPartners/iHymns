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
const rules = (shell, root, bar) => [
    ['the song side of a list section is a NavigationStack bound to the saved path',
        /NavigationStack\(path:\s*navigationState\.pathBinding\(for:\s*section\)\)\s*\{[^]*?ihSectionDestinations/.test(shell)],
    ['the sidebar toggle of the list column is removed (one sidebar button)', /toolbar\(removing:\s*\.sidebarToggle\)/.test(shell)],
    ['a song deep link opens through the saved path', /navigationState\.open\(songId,\s*in:\s*section\)/.test(root) && /popToRoot\(section\)/.test(root)],
    ['the bottom bars are a safe-area strip, not the tab accessory', /safeAreaInset\(edge:\s*\.bottom\)/.test(shell) && !/tabViewBottomAccessory/.test(shell)],
    ['the now-playing bar owns no sheet', !/\.sheet\(/.test(bar)],
];
const good = rules(stripSwift(read(base + 'AdaptiveTabShell.swift')), stripSwift(read(base + 'RootContainerView.swift')), stripSwift(read(base + 'NowPlayingBar.swift')));
good.forEach(([n, c]) => check(n, c));
// Self-test: the rules must fail on a broken sample.
const broken = rules('TabView { Text("x") }.tabViewBottomAccessory { }', '', '.sheet(isPresented: x) {}');
check('self-test: every rule fails on a broken sample', broken.every(([, c]) => !c));
if (failures) { console.log(failures + ' failed'); process.exit(1); }
console.log('OK');
