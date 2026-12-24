/**
 * tests/test-apple-siri-song-search.js - Siri finds songs by their words, only through the filtered search (#2347, V1)
 *
 * ELI5
 * ----
 * "Search iHymns for how sweet the sound" must (1) always say the app's name, (2) only ever offer songs that the
 * filtered search returns (so a song this build may not show is never spoken or opened), and (3) not pretend a TV
 * is connected before the phone-to-TV link (phase R1) exists.
 *
 * Detailed (rules #34, #35, #57; decisions D-017..D-020, D-044)
 * -------------------------------------------------------------
 * Swift cannot be compiled by Node, so this reads the source (comments stripped, files found from the tree, not
 * typed). Behaviour is proven by `swift test --filter SiriSongSearch` and the iOS / macOS builds. Checks:
 *  - every App Shortcut phrase in the provider includes the app name, none is repeated, at most ten shortcuts;
 *  - every intent in AppIntents/ that searches or shows songs has a shortcut;
 *  - the ONLY code in AppIntents/ that calls the server search is the one extension (`songsForSiriSearch`); the
 *    entity query and the search intent go through it, never through a raw catalogue match or `client.search`;
 *  - the merge drops a server hit that is not in the scoped on-device catalogue;
 *  - "Show on TV" invents no transport and says "No TV is connected" while the seam reports none.
 * Mutations tried (each red, then restored): a phrase without the app name; the entity query bypassing the filtered
 * search; an intent calling the server search itself; the merge without its catalogue check; Show on TV using a
 * network call; Show on TV not throwing when no TV; a missing "No TV is connected" sentence.
 *
 * Usage: node tests/test-apple-siri-song-search.js
 */
import { swiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.join('\n        '));
}
const appFiles = swiftFiles().filter((f) => !/(^|\/)(Tests|UITests)\//.test(f));
const find = (suffix) => {
    const hit = appFiles.filter((f) => f.endsWith(suffix));
    if (hit.length !== 1) throw new Error('expected exactly one ' + suffix + ', found ' + hit.length);
    return hit[0];
};
const intentFiles = appFiles.filter((f) => /IHFeatures\/AppIntents\/[^/]+\.swift$/.test(f));

function judgeShortcuts(intentNames, providerSrc) {
    const code = stripSwift(providerSrc, { blankStrings: false });
    const p = [];
    const blocks = [...code.matchAll(/AppShortcut\(\s*intent:\s*(\w+)\(\),\s*phrases:\s*\[([\s\S]*?)\]/g)];
    for (const n of intentNames) if (!blocks.some((b) => b[1] === n)) p.push(n + ' has no App Shortcut');
    if (blocks.length > 10) p.push(blocks.length + ' App Shortcuts; Apple allows at most 10');
    const seen = new Set();
    for (const b of blocks) {
        for (const ph of [...b[2].matchAll(/"([^"]*)"/g)].map((x) => x[1])) {
            if (!ph.includes('\\(.applicationName)')) p.push('phrase without the app name: ' + ph);
            if (seen.has(ph.toLowerCase())) p.push('phrase used twice: ' + ph);
            seen.add(ph.toLowerCase());
        }
    }
    return p;
}

// Files in AppIntents/ with the exact source, so a mutation can replace one.
function judgeDoor(files) {
    const p = [];
    let door = 0;
    for (const [name, src] of Object.entries(files)) {
        const code = stripSwift(src);
        const callsServer = /\.search\(\s*query:/.test(code) || /\bsearchByNumber\(/.test(code);
        if (callsServer) {
            if (name.endsWith('AppRootViewModel+SiriSearch.swift')) door++;
            else p.push(name + ' calls the server search itself; only songsForSiriSearch may');
        }
    }
    if (door !== 1) p.push('expected exactly one server-search door (AppRootViewModel+SiriSearch.swift), found ' + door);
    const query = stripSwift(files['SongEntityQuery.swift']);
    const m = /func entities\(matching string: String\) async throws -> \[SongEntity\] \{([\s\S]*?)\n    \}/.exec(query);
    if (!m) p.push('SongEntityQuery.entities(matching:) not found');
    else if (!/songsForSiriSearch\(string\)/.test(m[1]) || /songSummariesForIntents|SongEntityResolver\.match/.test(m[1])) p.push('entities(matching:) must go through songsForSiriSearch only');
    const intent = stripSwift(files['SearchSongsIntent.swift']);
    if (!/songsForSiriSearch\(words\)/.test(intent)) p.push('SearchSongsIntent does not use songsForSiriSearch');
    if (/songSummariesForIntents|SongEntityResolver/.test(intent)) p.push('SearchSongsIntent reads the catalogue itself');
    if (!/ShowInAppSearchResultsIntent/.test(intent)) p.push('SearchSongsIntent is not a ShowInAppSearchResultsIntent');
    return p;
}

function judgeMerge(src) {
    const code = stripSwift(src);
    const p = [];
    if (!/known\.isEmpty \|\| known\.contains\(song\.songId\)/.test(code)) p.push('the merge does not drop a server hit missing from the scoped catalogue');
    if (!/AppRootViewModel\.songsMatching\(trimmed, in: catalogue\)/.test(code)) p.push('the local match is not the one shared matcher (songsMatching)');
    return p;
}

function judgeTV(src, support) {
    const code = stripSwift(src);
    const p = [];
    if (/\b(URLSession|NWConnection|NWBrowser|WebSocket|MultipeerConnectivity|GroupActivities|APIClient)\b/.test(code)) p.push('Show on TV invents a transport; R1 (RemoteLinkController) owns it');
    if (!/guard link\.hasPairedTV else \{ throw AppIntentGateError\.noTVConnected \}/.test(code)) p.push('Show on TV does not say no TV is connected when none is paired');
    if (!/static var connectedTV: String\? \{ RemoteLinkController\.shared\.connectedTVName \}/.test(code)) p.push('the TV seam must read the real link (R1, RemoteLinkController)');
    if (!/No TV is connected\./.test(stripSwift(support, { blankStrings: false }))) p.push('the spoken "No TV is connected." sentence is missing');
    return p;
}

const files = Object.fromEntries(intentFiles.map((f) => [f.split('/').pop(), read(f)]));
const provider = read(find('Apps/iHymns/Sources/IHymnsAppShortcuts.swift'));
const merge = read(find('IHFeatures/AppIntents/SiriSongSearch.swift'));
const tv = files['ShowOnTVIntent.swift'];
const support = files['AppIntentSupport.swift'];

check('search and Show on TV have shortcuts; every phrase has the app name; no repeats; at most ten', judgeShortcuts(['SearchSongsIntent', 'ShowOnTVIntent'], provider));
check('results come only through the one filtered search (songsForSiriSearch)', judgeDoor(files));
check('the merge keeps only songs the scoped on-device list also has', judgeMerge(merge));
check('Show on TV invents no transport and says so while none is connected', judgeTV(tv, support));

function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const sub = (s, a, b) => { if (!s.includes(a)) throw new Error('mutation target not found: ' + a); return s.replace(a, b); };
mustFail('phrase without the app name', judgeShortcuts(['SearchSongsIntent', 'ShowOnTVIntent'], sub(provider, '"Find a song in \\(.applicationName)"', '"Find a song"')));
mustFail('search intent without a shortcut', judgeShortcuts(['SearchSongsIntent', 'ShowOnTVIntent'], sub(provider, 'intent: SearchSongsIntent()', 'intent: JoinServiceByCodeIntent()')));
mustFail('entity query bypasses the filtered search', judgeDoor({ ...files, 'SongEntityQuery.swift': sub(files['SongEntityQuery.swift'], 'await rootViewModel.songsForSiriSearch(string).map(SongEntity.init(summary:))', 'SongEntityResolver.match(string, in: await rootViewModel.songSummariesForIntents())') }));
mustFail('an intent calls the server search itself', judgeDoor({ ...files, 'OpenSongIntent.swift': files['OpenSongIntent.swift'] + '\nlet x = try await client.search(query: "a")\n' }));
mustFail('search intent reads the catalogue', judgeDoor({ ...files, 'SearchSongsIntent.swift': sub(files['SearchSongsIntent.swift'], 'songsForSiriSearch(words)', 'songSummariesForIntents()') }));
mustFail('merge loses its catalogue check', judgeMerge(sub(merge, 'known.isEmpty || known.contains(song.songId)', 'true')));
mustFail('merge forks the matcher', judgeMerge(sub(merge, 'AppRootViewModel.songsMatching(trimmed, in: catalogue)', 'catalogue.filter { $0.title.contains(trimmed) }')));
mustFail('Show on TV uses the network', judgeTV(tv + '\nlet s = URLSession.shared\n', support));
mustFail('Show on TV does not throw', judgeTV(sub(tv, 'throw AppIntentGateError.noTVConnected', 'return .result(dialog: "x")'), support));
mustFail('TV seam claims a TV', judgeTV(sub(tv, 'static var connectedTV: String? { RemoteLinkController.shared.connectedTVName }', 'static var connectedTV: String? { "TV" }'), support));
mustFail('missing sentence', judgeTV(tv, sub(support, 'No TV is connected.', 'Done.')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
