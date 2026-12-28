/**
 * tests/test-apple-empty-songbooks.js - the Apple apps never list a songbook with no songs (#2410, D-122)
 *
 * ELI5
 * ----
 * A hymnal with nothing in it is just clutter. All the apps get their list of songbooks from ONE place
 * (`AppRootViewModel.songbooks()`), which drops empty ones through ONE rule (`SongbookListing.listed`).
 * This guard fails if some other screen fetches the list straight from the server, or if someone hides
 * empty books by hand somewhere else (a second copy of the rule that could drift).
 *
 * Detailed (rule #34)
 * -------------------
 * Files come from the tree (`swiftFiles()`), comments are stripped before searching. Checks:
 *  1. Only the funnel file calls `apiClient.songbooks()` / `.songbooks` endpoint, and it calls
 *     `SongbookListing.listed(` on the result.
 *  2. No file outside `SongbookListing.swift` compares a `songCount` with 0 (or `>= 1`) by hand.
 *  3. The deep-link resolver reads the list only through `rootViewModel.songbooks()` and keeps its
 *     "not found" screen, so a link to an empty book shows the normal not-available screen.
 * 4. `listed` keeps `!isKnownEmpty($0)` (so flipping the test, e.g. to `isKnownEmpty($0)`, turns this red).
 * Mutation-proven: calling `apiClient.songbooks()` or `client.songbooks()` in a view, deleting the `listed(` call, or adding
 * `.filter { $0.songCount > 0 }` in a view each turns this red.
 *
 * Usage: node tests/test-apple-empty-songbooks.js
 */
import { swiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, cond, detail) {
    if (!cond) { failures++; console.error(`FAIL ${name}${detail ? `: ${detail}` : ''}`); }
    else console.log(`ok   ${name}`);
}

const FUNNEL = 'appApple/Packages/iHymnsKit/Sources/IHFeatures/AppRootViewModel+Catalog.swift';
const RULE = 'appApple/Packages/iHymnsKit/Sources/IHModels/SongbookListing.swift';
const API_DIR = 'appApple/Packages/iHymnsKit/Sources/IHAPI/';

// Any `<something>.songbooks()` call whose receiver is not `rootViewModel` (so `client.songbooks()`, `self.api.songbooks()`,
// `viewModel.songbooks()` are all caught, not just a variable named apiClient), plus the raw endpoint and decoder.
const DIRECT_FETCH = /\b(?!rootViewModel\b)\w+\??\.songbooks\s*\(|Endpoint\.songbooks\b|\bdecodeSongbooks\s*\(/;
const HAND_FILTER = /\bsongCount\s*(?:>|<=|<|==|!=)\s*0\b|\bsongCount\s*>=\s*1\b/;

/** Lines in `raw` (comments stripped) that match `re`. */
function hits(raw, re) {
    return stripSwift(raw).split('\n').map((l, i) => [i + 1, l.trim()]).filter(([, l]) => re.test(l));
}

// Self-tests: the detectors must be able to fail.
check('selftest: direct server fetch is caught', hits('let b = try await apiClient.songbooks()', DIRECT_FETCH).length === 1);
check('selftest: hand filter is caught', hits('books.filter { $0.songCount > 0 }', HAND_FILTER).length === 1);
check('selftest: plural check is not a hand filter', hits('songCount == 1 ? "song" : "songs"', HAND_FILTER).length === 0);
check('selftest: any receiver other than rootViewModel is caught', hits('let b = try await client.songbooks()', DIRECT_FETCH).length === 1 && hits('try await self.api?.songbooks()', DIRECT_FETCH).length === 1);
check('selftest: rootViewModel receiver is allowed', hits('try? await rootViewModel.songbooks()', DIRECT_FETCH).length === 0);
check('selftest: comment mention is ignored', hits('// apiClient.songbooks() is used here', DIRECT_FETCH).length === 0);

for (const rel of swiftFiles()) {
    if (/\/Tests\//.test(rel) || rel === FUNNEL || rel.startsWith(API_DIR)) continue;
    const raw = read(rel);
    const f = hits(raw, DIRECT_FETCH);
    check(`${rel}: songbook list comes only through AppRootViewModel.songbooks()`, f.length === 0, f.map(([n, l]) => `line ${n}: ${l}`).join('; '));
    if (rel !== RULE) {
        const h = hits(raw, HAND_FILTER);
        check(`${rel}: no hand-written empty-songbook rule`, h.length === 0, h.map(([n, l]) => `line ${n}: ${l}`).join('; '));
    }
}

const funnel = stripSwift(read(FUNNEL));
check('funnel: songbooks() passes the server list through SongbookListing.listed',
    /SongbookListing\.listed\(\s*try await apiClient\.songbooks\(\)\s*\)/.test(funnel));

const rule = stripSwift(read(RULE));
check('rule: SongbookListing hides books whose count is zero or less', /songCount\s*<=\s*0/.test(rule) && /static func listed/.test(rule));
check('rule: listed() drops exactly the known-empty books (keeps !isKnownEmpty)', /filter\s*\{\s*!\s*isKnownEmpty\(\s*\$0\s*\)\s*\}/.test(rule));

const deep = stripSwift(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/DeepLinkDestinationView.swift'));
check('deep link: resolver reads the list only through rootViewModel.songbooks()', /rootViewModel\.songbooks\(\)/.test(deep));
check('deep link: a book not in the list shows the not-found screen', /case \.notFound:[\s\S]*ContentUnavailableView\(\s*"Songbook Not Found"/.test(deep));

if (failures) { console.error(`\n${failures} check(s) failed`); process.exit(1); }
console.log('\nAll empty-songbook checks passed');
