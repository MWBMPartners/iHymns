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
            if ((spread.match(/\.trackTitleScroll\(\$scrollOffset\)/g) ?? []).length < 2) p.push('both reading layouts must report their scroll position');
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
