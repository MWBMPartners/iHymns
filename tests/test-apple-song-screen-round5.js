/**
 * tests/test-apple-song-screen-round5.js - guards for the fourth review of the iPhone song screen (#2403, D-125, D-130)
 *
 * ELI5: three serious faults were found: the now-playing strip covered the end of ordinary pages (and the
 * set-list Undo button), Back from a song forgot the songbook, and on a large iPhone sideways the song buttons
 * sat under the tab bar. Swift cannot be compiled here, so this reads the Swift source as text and checks each
 * rule; the run then damages the source once per rule and requires that rule to go red (rule #34).
 *
 *   node tests/test-apple-song-screen-round5.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, stripSwift(read(f))]));
const fileDeclaring = (files, decl) => Object.entries(files).find(([f, s]) => !f.includes('/Tests/') && new RegExp(decl).test(s));
const src = (files, decl) => fileDeclaring(files, decl)?.[1] ?? '';
function mapFile(files, decl, fn) {
    const hit = fileDeclaring(files, decl);
    if (!hit) throw new Error('mutation target missing: ' + decl);
    return { ...files, [hit[0]]: fn(hit[1]) };
}

const RULES = [
    {
        name: 'S1 ordinary pages leave room at the end for the strip; the Undo bar sits above the strip',
        check(files) {
            const p = [];
            const shell = src(files, 'struct AdaptiveTabShell');
            if (!/sectionContent\(section\)[\s\S]{0,400}?\.contentMargins\(\.bottom, navigationState\.songPageShowing \? 0 : navigationState\.bottomStripHeight, for: \.scrollContent\)/.test(shell)) p.push('ordinary pages do not leave room for the strip (contentMargins on the section content)');
            const sl = src(files, 'struct SetlistsView');
            if (!/SetlistUndoBar\(rootViewModel: rootViewModel\)\.padding\(\.bottom, inShell \? \(navigationState\?\.bottomStripHeight \?\? 0\) : 0\)/.test(sl)) p.push('the Undo bar is not lifted above the strip');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'struct AdaptiveTabShell', (s) => s.replace('.contentMargins(.bottom, navigationState.songPageShowing ? 0 : navigationState.bottomStripHeight, for: .scrollContent)', '')),
            (f) => mapFile(f, 'struct SetlistsView', (s) => s.replace('.padding(.bottom, inShell ? (navigationState?.bottomStripHeight ?? 0) : 0)', '')),
        ],
    },
    {
        name: 'S2 a pushed page going Back does not make a closed phone forget the book',
        check(files) {
            const nav = src(files, 'func compactColumnBinding');
            const p = [];
            if (!/if isCollapsed, self\.depth\(of: section\) > 0 \{ return \}\s*if isCollapsed \{ self\.clearSelection\(section\)/.test(nav)) p.push('.sidebar while a page is still pushed is not ignored when collapsed');
            return p;
        },
        breakIt: (f) => mapFile(f, 'func compactColumnBinding', (s) => s.replace('if isCollapsed, self.depth(of: section) > 0 { return }', '')),
    },
    {
        name: 'S3 wide-and-short phones, and wide screens with a tab bar at the bottom, put the song buttons in the top bar; the lift follows what is drawn and the real room',
        check(files) {
            const p = [];
            const plan = src(files, 'enum SongButtonPlan');
            if (!/static func usesBottomBar\(widthIsRegular: Bool, heightIsCompact: Bool, tabBarAtBottom: Bool = false\) -> Bool \{\s*!\(widthIsRegular && \(heightIsCompact \|\| tabBarAtBottom\)\)/.test(plan)) p.push('the placement rule is missing (wide and short, or wide with a tab bar at the bottom)');
            for (const [decl, label] of [['struct SongDetailToolbarContent', 'the song toolbar'], ['struct SongComparisonView', 'Compare'], ['struct SongDetailView', 'the song page']]) {
                if (!/tabBarAtBottom: navigationState\?\.tabBarAtBottom \?\? false/.test(src(files, decl))) p.push(label + ' does not ask whether a tab bar sits at the bottom');
            }
            const tb = src(files, 'struct SongDetailToolbarContent');
            if (!/SongButtonPlan\.usesBottomBar\([^)]*\) \? \.bottomBar : \.primaryAction/.test(tb)) p.push('the song toolbar does not move up when wide and short');
            const cmp = src(files, 'struct SongComparisonView');
            if (!/buttonsAtBottom \? \.bottomBar : \.primaryAction/.test(cmp) || !/registersAsSongPage\(buttonsShown: buttonsAtBottom\)/.test(cmp)) p.push('Compare does not follow the same placement');
            const det = src(files, 'struct SongDetailView');
            if (!/registersAsSongPage\(buttonsShown: !buttonsHidden && SongButtonPlan\.usesBottomBar/.test(det)) p.push('the song page counts bottom buttons it does not draw');
            const nav = src(files, 'class AppNavigationState');
            if (!/let tab = tabBarHiddenForSong \? 0 : tabBarHeight/.test(nav) || !/lift = max\(tab, songBottomButtonsShowing/.test(nav)) p.push('the lift is not the larger of the tab bar and the song buttons');
            if (!/return min\(lift, liftRoom\)/.test(nav)) p.push('the lift is not capped to the real room');
            if (/maxBottomLift/.test(nav)) p.push('the fixed 120-point cap is back');
            if (!/max\(0, shellHeight - Self\.topRoomReserve - bottomStripHeight\)/.test(nav)) p.push('the room is not the shell height less the top reserve and the strip');
            if (!/var tabBarAtBottom: Bool \{ tabBarHeight >= Self\.tabBarAtBottomMinimum \}/.test(nav)) p.push('a tab bar at the bottom is not measured');
            if (!/guard songPageShowing else \{ return bottomStripHeight \}\s*return bottomStripHeight \+ max\(0, bottomLift - tabBarHeight\)/.test(nav)) p.push('a list beside a song (or an ordinary page) does not leave room for the strip and its lift (S1)');
            if (!/let inset = tabBarHiddenForSong \? tabContentBottomInset : rawTabInset\s*return max\(0, \(inset - screenBottomInset\)\.rounded\(\)\)/.test(nav)) p.push('the tab bar height ignores the latest report or is not rounded (S2)');
            const shell = src(files, 'struct AdaptiveTabShell');
            if (!/navigationState\.tabBarHiddenForSong = hidden/.test(shell)) p.push('the shell does not say when it hides the tab bar');
            if (!/guard section == navigationState\.selectedSection else \{ return \}\s*let inset = inset\.rounded\(\)\s*navigationState\.rawTabInset = inset\s*guard !\(horizontalSizeClass/.test(shell)) p.push('the shell does not record the latest tab report before skipping (S2)');
            if (!/navigationState\.shellHeight = \$0/.test(shell)) p.push('the shell does not measure its height');
            if (!/\.contentMargins\(\.bottom, navigationState\.listColumnBottomMargin, for: \.scrollContent\)/.test(shell)) p.push('the list column leaves no room at its end beside an open song');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'enum SongButtonPlan', (s) => s.replace('!(widthIsRegular && (heightIsCompact || tabBarAtBottom))', 'true')),
            (f) => mapFile(f, 'struct SongDetailToolbarContent', (s) => s.replace('? .bottomBar : .primaryAction', '? .bottomBar : .bottomBar')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('return min(lift, liftRoom)', 'return lift')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('return min(lift, liftRoom)', 'return min(lift, Self.maxBottomLift)')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('shellHeight - Self.topRoomReserve - bottomStripHeight', 'shellHeight - bottomStripHeight')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('return bottomStripHeight + max(0, bottomLift - tabBarHeight)', 'return bottomStripHeight + 1')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('guard songPageShowing else { return bottomStripHeight }', 'guard songPageShowing else { return 0 }')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('tabBarHiddenForSong ? tabContentBottomInset : rawTabInset', 'tabContentBottomInset')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('(inset - screenBottomInset).rounded()', '(inset - screenBottomInset)')),
            (f) => mapFile(f, 'struct AdaptiveTabShell', (s) => s.replace('navigationState.rawTabInset = inset', '')),
            (f) => mapFile(f, 'struct AdaptiveTabShell', (s) => s.replace('.contentMargins(.bottom, navigationState.listColumnBottomMargin, for: .scrollContent)', '')),
            (f) => mapFile(f, 'struct SongDetailView', (s) => s.replace('tabBarAtBottom: navigationState?.tabBarAtBottom ?? false', 'tabBarAtBottom: false')),
            (f) => mapFile(f, 'struct SongComparisonView', (s) => s.replace('tabBarAtBottom: navigationState?.tabBarAtBottom ?? false', 'tabBarAtBottom: false')),
            (f) => mapFile(f, 'enum SongButtonPlan', (s) => s.replace('(heightIsCompact || tabBarAtBottom)', 'heightIsCompact')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('max(tab, songBottomButtonsShowing', '(songBottomButtonsShowing')),
        ],
    },
];

let failures = 0;
const files = load();
console.log('Apple song screen, fourth review (#2403)');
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
