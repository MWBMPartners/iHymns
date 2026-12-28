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
        name: 'S3 wide-and-short phones put the song buttons in the top bar and the lift follows what is drawn',
        check(files) {
            const p = [];
            const plan = src(files, 'enum SongButtonPlan');
            if (!/static func usesBottomBar\(widthIsRegular: Bool, heightIsCompact: Bool\) -> Bool \{ !\(widthIsRegular && heightIsCompact\) \}/.test(plan)) p.push('the placement rule is missing');
            const tb = src(files, 'struct SongDetailToolbarContent');
            if (!/SongButtonPlan\.usesBottomBar\([^)]*\) \? \.bottomBar : \.primaryAction/.test(tb)) p.push('the song toolbar does not move up when wide and short');
            const cmp = src(files, 'struct SongComparisonView');
            if (!/buttonsAtBottom \? \.bottomBar : \.primaryAction/.test(cmp) || !/registersAsSongPage\(buttonsShown: buttonsAtBottom\)/.test(cmp)) p.push('Compare does not follow the same placement');
            const det = src(files, 'struct SongDetailView');
            if (!/registersAsSongPage\(buttonsShown: !buttonsHidden && SongButtonPlan\.usesBottomBar/.test(det)) p.push('the song page counts bottom buttons it does not draw');
            const nav = src(files, 'class AppNavigationState');
            if (!/let tab = tabBarHiddenForSong \? 0 : tabBarHeight/.test(nav) || !/lift = max\(tab, songBottomButtonsShowing/.test(nav)) p.push('the lift is not the larger of the tab bar and the song buttons');
            if (!/return min\(lift, Self\.maxBottomLift\)/.test(nav)) p.push('the lift is not capped');
            const shell = src(files, 'struct AdaptiveTabShell');
            if (!/navigationState\.tabBarHiddenForSong = hidden/.test(shell)) p.push('the shell does not say when it hides the tab bar');
            return p;
        },
        breaks: [
            (f) => mapFile(f, 'enum SongButtonPlan', (s) => s.replace('!(widthIsRegular && heightIsCompact)', 'true')),
            (f) => mapFile(f, 'struct SongDetailToolbarContent', (s) => s.replace('? .bottomBar : .primaryAction', '? .bottomBar : .bottomBar')),
            (f) => mapFile(f, 'class AppNavigationState', (s) => s.replace('return min(lift, Self.maxBottomLift)', 'return lift')),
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
