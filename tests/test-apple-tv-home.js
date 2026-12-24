/**
 * tests/test-apple-tv-home.js - the rules the Apple TV shelf Home must never break
 * (H1, issue #2343, decisions D-043 and D-045, plan docs/plans/apple-tv-programme.md section H1)
 *
 * ELI5
 * ----
 * The TV's first screen shows shelves of song tiles. Seven things must stay true or it turns unsafe
 * (a hidden song's title on a hall TV) or awkward (a private history shown to the room):
 *   1. Home is the FIRST tab, and tab numbers are named, never bare numbers.
 *   2. The "shown on this TV" notebook stores song numbers and times only, never titles.
 *   3. Every tile comes from the catalogue the server already filtered for this reader. Nothing else
 *      supplies a title, and the Home files never ask the server for songs themselves.
 *   4. "Continue" is this-TV-only by default; the account's history joins only when the "This is my own
 *      TV" switch is on AND someone is signed in. The switch is off unless the person turns it on.
 *   5. A change of reader (sign-in, sign-out, scope change) empties Home's notebook, today's song and
 *      songbooks, and sign-out turns the own-TV switch off.
 *   6. Text uses text styles (no fixed sizes), tiles have spoken labels, and motion respects Reduce Motion.
 *   7. A tile press goes through the one projection path (`selectSong`); Home never builds its own.
 *
 * Detailed (rules #34, #35)
 * -------------------------
 * Files are found by walking the tree (non-test Swift); the Home files are FOUND by content/name pattern
 * (TVHome*, TVShelfRow, RecentlyProjectedStore), never from a typed list. Comments are stripped first.
 * Each check is a pure function; the self-test at the end runs each on a deliberately broken copy and
 * requires it to fail. Mutations tried when this was written (each went red, then was restored): `.tag(0)`
 * in TVRootView; a `title` field in RecentlyProjectedEntry; `rootViewModel.apiClient` in a Home file; a
 * tile built from `viewed.title`; dropping the `ownTV, isSignedIn` condition; `= true` on the switch;
 * deleting `home.reset()`; `.font(.system(size: 40))`; removing `accessibilityReduceMotion`; building a
 * `ProjectionViewModel(` in a Home file.
 *
 * Usage: node tests/test-apple-tv-home.js
 */
import { appSwiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.slice(0, 5).join('\n        '));
}

const files = appSwiftFiles().map((f) => ({ file: f, code: stripSwift(read(f)) }));
const base = (f) => f.file.split('/').pop();
const HOME_FILE = /^(TVHome\w*|TVShelfRow|RecentlyProjectedStore)\.swift$/;
const homeFiles = files.filter((f) => HOME_FILE.test(base(f)));
const named = (n) => files.find((f) => base(f) === n + '.swift');
const joined = (list) => list.map((f) => f.code).join('\n');

// 1 ---------------------------------------------------------------------------------------------------
function homeIsFirstTab(rootCode) {
    const bad = [];
    const e = rootCode.match(/enum\s+TVTab\s*:\s*Int\s*\{([\s\S]*?)\}/);
    if (!e || !/case\s+home\s*=\s*0\b/.test(e[1])) bad.push('TVTab.home must be the first case, raw value 0');
    if (/\.tag\(\s*\d/.test(rootCode)) bad.push('a tab uses a bare number tag; use TVTab');
    if (!/TVHomeView\([\s\S]*?\.tag\(\s*TVTab\.home\.rawValue\s*\)/.test(rootCode)) bad.push('TVHomeView is not tagged TVTab.home');
    const order = [...rootCode.matchAll(/\.tag\(\s*TVTab\.(\w+)\.rawValue\s*\)/g)].map((m) => m[1]);
    if (order[0] !== 'home') bad.push('the first tab in the TabView is not Home: ' + order.join(','));
    return bad;
}

// 2 ---------------------------------------------------------------------------------------------------
function storeHasNoTitle(storeCode) {
    const bad = [];
    const m = storeCode.match(/struct\s+RecentlyProjectedEntry[^{]*\{([\s\S]*?)\n\}/);
    if (!m) return ['RecentlyProjectedEntry not found'];
    if (/\btitle\b|\bname\b/i.test(m[1])) bad.push('RecentlyProjectedEntry has a title or name field');
    if (!/\bsongId\b/.test(m[1])) bad.push('RecentlyProjectedEntry no longer stores songId');
    return bad;
}

// 3 ---------------------------------------------------------------------------------------------------
function tilesOnlyFromFilteredCatalogue(list, shelvesCode, modelCode) {
    const bad = [];
    for (const { file, code } of list) {
        if (/\bapiClient\b|\.songDetail\(|\.searchSongs|\bofflineStore\b|songSummaries|URLSession|\.songOfTheDay\(\)/.test(code) && !/TVHomeViewModel/.test(file)) {
            bad.push(file + ' reaches the server or the offline store for songs');
        }
    }
    if (/\bapiClient\b|\.songDetail\(|\.searchSongs|songSummaries/.test(modelCode)) bad.push('TVHomeViewModel asks for songs itself');
    if (!/catalogue:\s*rootViewModel\.loadedCatalogue/.test(modelCode)) bad.push('shelves are not built from rootViewModel.loadedCatalogue');
    if (!/func\s+tile\([^)]*\)[^{]*\{\s*byId\[/.test(shelvesCode)) bad.push('TVHomeShelves.tile no longer resolves through the catalogue lookup');
    if (/\b(viewed|entry|history)\w*\.(title|songbookName|number)\b/.test(shelvesCode)) bad.push('a tile takes a title or number from stored history, not the catalogue');
    if (/TVSongTile\(\s*(viewed|entry|RecentlyViewedSong)/.test(shelvesCode)) bad.push('a tile is built from stored history');
    if (!/guard\s+state\s*==\s*\.ready/.test(modelCode)) bad.push('shelves are drawn while the catalogue is not ready');
    return bad;
}

// 4 ---------------------------------------------------------------------------------------------------
function continueIsThisTVByDefault(shelvesCode, settingsCode, tilesAndViewCode) {
    const bad = [];
    const use = [...shelvesCode.matchAll(/\baccountHistory\b/g)].length;
    const gated = /if\s+ownTV\s*,\s*isSignedIn\s*\{[\s\S]*?\baccountHistory\b/.test(shelvesCode);
    if (!gated) bad.push('account history is not behind `if ownTV, isSignedIn`');
    if (use > 3) bad.push('accountHistory is used in more places than the one gated block');
    if (!/@AppStorage\(TVHomeSettings\.ownTVKey\)\s*private\s+var\s+isOwnTV\s*=\s*false/.test(settingsCode)) bad.push('the own-TV switch does not default to false');
    if (!/defaults\.bool\(forKey:\s*ownTVKey\)/.test(settingsCode)) bad.push('isOwnTV is not read as a plain bool (default false)');
    if (/register\(defaults/.test(settingsCode + tilesAndViewCode)) bad.push('something registers a default for the switch');
    if (!/@AppStorage\(TVHomeSettings\.ownTVKey\)\s*private\s+var\s+ownTV\s*=\s*false/.test(tilesAndViewCode)) bad.push('TVHomeView does not read the switch with a false default');
    return bad;
}

// 5 ---------------------------------------------------------------------------------------------------
function clearsOnChange(viewCode, modelCode) {
    const bad = [];
    if (!/ihContentScopeDidReset/.test(viewCode)) bad.push('TVHomeView does not listen for .ihContentScopeDidReset');
    const m = modelCode.match(/func\s+handleScopeReset[\s\S]*?\n    \}/);
    if (!m) return bad.concat('handleScopeReset not found');
    for (const need of [/store\.clear\(\)/, /recentlyProjected\s*=\s*\[\]/, /songbooks\s*=\s*\[\]/, /home\.reset\(\)/, /setOwnTV\(\s*false/, /signedOut/, /loadCatalogue\(\)/]) {
        if (!need.test(m[0])) bad.push('handleScopeReset no longer does: ' + need);
    }
    if (!/isRefreshingAfterReset\s*\{\s*return\s+\.loading/.test(modelCode)) bad.push('Home can show the old list while the catalogue reloads');
    return bad;
}

// 6 ---------------------------------------------------------------------------------------------------
function accessible(list) {
    const bad = [];
    const all = joined(list);
    if (/\.font\(\s*\.system\(\s*size|Font\.system\(\s*size|\.font\(\s*\.custom\(/.test(all)) bad.push('a Home file uses a fixed font size');
    const shelf = list.find((f) => base(f) === 'TVShelfRow.swift');
    if (!shelf || !/accessibilityReduceMotion/.test(shelf.code)) bad.push('TVShelfRow does not read Reduce Motion');
    if (shelf && /\.animation\(/.test(shelf.code) && !/reduceMotion\s*\?\s*nil/.test(shelf.code)) bad.push('the tile animates without checking Reduce Motion');
    const view = list.find((f) => base(f) === 'TVHomeView.swift');
    if (view) {
        const buttons = (view.code.match(/\b(Button\s*\{|NavigationLink\s*\()/g) || []).length;
        const labels = (view.code.match(/\.accessibilityLabel\(/g) || []).length;
        if (labels < 2) bad.push('TVHomeView tiles have no spoken labels');
        if (buttons - labels > 2) bad.push('some Home buttons have no spoken label (' + buttons + ' buttons, ' + labels + ' labels)');
    }
    return bad;
}

// 7 ---------------------------------------------------------------------------------------------------
function oneProjectionPath(list, rootCode) {
    const bad = [];
    for (const { file, code } of list) if (/ProjectionViewModel\s*\(|\.selectSong\(/.test(code)) bad.push(file + ' projects or builds a projection itself');
    if (!/project:\s*\{\s*id\s+in\s+await\s+projectionViewModel\.selectSong\(songId:\s*id\)\s*\}/.test(rootCode)) bad.push('TVRootView no longer hands Home the ONE projectionViewModel.selectSong');
    if (!/recordProjected/.test(rootCode)) bad.push('TVRootView no longer records what was projected');
    return bad;
}

const root = named('TVRootView');
const store = named('RecentlyProjectedStore');
const shelves = named('TVHomeShelves');
const model = named('TVHomeViewModel');
const settings = named('TVHomeSettings');
const view = named('TVHomeView');
const present = [root, store, shelves, model, settings, view].every(Boolean);
if (!present) { console.log('  FAIL  a Home file is missing'); process.exit(1); }

const run = (r = root.code, st = store.code, sh = shelves.code, md = model.code, se = settings.code, vw = view.code, list = homeFiles) => ({
    'Home is the first tab, tab numbers are named': homeIsFirstTab(r),
    'the notebook stores ids and times, never titles': storeHasNoTitle(st),
    'every tile comes from the filtered catalogue': tilesOnlyFromFilteredCatalogue(list, sh, md),
    'Continue is this-TV-only by default': continueIsThisTVByDefault(sh, se, vw),
    'a change of reader empties Home': clearsOnChange(vw, md),
    'text styles, spoken labels, Reduce Motion': accessible(list),
    'one projection path': oneProjectionPath(list, r),
});

console.log('Apple TV Home (H1)');
for (const [name, problems] of Object.entries(run())) check(name, problems);

// ---- self-test: each mutation must turn exactly its check red -------------------------------------------------
function mut(code, from, to) {
    if (!(from instanceof RegExp ? from.test(code) : code.includes(from))) throw new Error('mutation target missing: ' + from);
    return code.replace(from, to);
}
const withFile = (list, name, code) => list.map((f) => (base(f) === name ? { ...f, code } : f));
const cases = [
    ['Home is the first tab, tab numbers are named', () => run(mut(root.code, /\.tag\(TVTab\.songbooks\.rawValue\)/, '.tag(2)'))],
    ['the notebook stores ids and times, never titles', () => run(undefined, mut(store.code, 'public let at: Date', 'public let at: Date\n    public let title: String'))],
    ['every tile comes from the filtered catalogue', () => run(undefined, undefined, undefined, mut(model.code, 'await rootViewModel.loadCatalogueIfNeeded()', 'let x = try await rootViewModel.apiClient.songs()'))],
    ['every tile comes from the filtered catalogue', () => run(undefined, undefined, mut(shelves.code, 'for viewed in accountHistory {', 'for viewed in accountHistory { _ = viewed.title'))],
    ['Continue is this-TV-only by default', () => run(undefined, undefined, mut(shelves.code, 'if ownTV, isSignedIn {', 'if isSignedIn {'))],
    ['Continue is this-TV-only by default', () => run(undefined, undefined, undefined, undefined, mut(settings.code, /isOwnTV\s*=\s*false/, 'isOwnTV = true'))],
    ['a change of reader empties Home', () => run(undefined, undefined, undefined, mut(model.code, 'home.reset()', ''))],
    ['a change of reader empties Home', () => run(undefined, undefined, undefined, undefined, undefined, mut(view.code, 'ihContentScopeDidReset', 'somethingElse'))],
    ['text styles, spoken labels, Reduce Motion', () => run(undefined, undefined, undefined, undefined, undefined, undefined,
        withFile(homeFiles, 'TVHomeTiles.swift', named('TVHomeTiles').code.replace('.font(.title3.bold())', '.font(.system(size: 40))')))],
    ['text styles, spoken labels, Reduce Motion', () => run(undefined, undefined, undefined, undefined, undefined, undefined,
        withFile(homeFiles, 'TVShelfRow.swift', mut(named('TVShelfRow').code, /accessibilityReduceMotion/g, 'somethingElse')))],
    ['one projection path', () => run(undefined, undefined, undefined, undefined, undefined, undefined,
        withFile(homeFiles, 'TVHomeView.swift', view.code + '\nlet p = ProjectionViewModel(fetchSongDetail: { _ in })'))],
];
for (const [name, go] of cases) {
    let problems;
    try { problems = go()[name]; } catch (e) { failures++; console.log('  FAIL  self-test setup: ' + e.message); continue; }
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: breaking "' + name + '" did not turn it red'); }
}
console.log(failures === 0 ? 'ALL PASS (' + cases.length + ' mutations proven)' : failures + ' FAILED');
process.exit(failures === 0 ? 0 : 1);
