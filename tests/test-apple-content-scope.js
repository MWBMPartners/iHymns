/**
 * test-apple-content-scope.js — the Apple store builds say "public-domain songs only" (#2280, D-017/D-018)
 *
 * ELI5: reads the source (Swift cannot be built here; `swift test` runs on macOS CI) and checks that the
 * header word the app sends is the same word the server accepts, that every app Info.plist carries the key
 * the build setting fills in, and that the client really attaches the header.
 *
 * MUTATIONS RUN (each fails this test, then restored): change the word in Shared.xcconfig; delete the
 * `setValue(scope` line from APIClient.swift; remove the key from one Info.plist; change the PHP constant;
 * (step 9 remainder) drop `removeAllSongSummaries` from the emptying; drop the post-sign-in refresh;
 * drop the sign-out clearing call; drop `optionalAuth` from the app_status endpoint.
 * (#2607) drop `waitsForSignIn: false`; add a second `.appStatus(` call or a second `applyContentScope(` call;
 * add `optionalAuth: false` to another action; use `URLSession.shared.data` in IHFeatures; drop the gate or the
 * lookup from `makeLive`; restore the sign-in after asking the site; drop the reader check on a late answer.
 * (#2607, D-264) set `sendsRoomToken: true` on another action; drop `mayKeepSongs` from a door to the store;
 * record a view without the question; drop `urlCache = nil`.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');
let failed = 0;
const t = (name, ok) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name); if (!ok) failed++; };

const php = read('appWeb/public_html/includes/pd_scope.php');
const phpWord = (php.match(/const PD_SCOPE_HEADER_VALUE = '([^']+)'/) || [])[1];
const xc = read('appApple/Config/Shared.xcconfig');
const xcWord = (xc.match(/^IH_CONTENT_SCOPE = (\S+)/m) || [])[1];
t('server word found', !!phpWord);
t('build setting word equals the server word', xcWord === phpWord);

const env = read('appApple/Packages/iHymnsKit/Sources/IHAPI/APIEnvironment.swift').replace(/\/\/.*$/gm, '');
t('Swift only sends the exact word', env.includes('plistValue == "' + phpWord + '"'));
t('Debug builds send nothing', /#if DEBUG\s+nil\s+#else/.test(env));

const client = read('appApple/Packages/iHymnsKit/Sources/IHAPI/APIClient.swift').replace(/\/\/.*$/gm, '');
t('client attaches the header on every request', client.includes('request.setValue(scope, forHTTPHeaderField: "X-iHymns-Content-Scope")'));

// Every Info.plist that carries IHAPIChannel must carry IHContentScope (derived from the tree).
const plists = execSync('git ls-files "appApple/**/Info.plist"', { cwd: root }).toString().split('\n').filter(Boolean);
const withChannel = plists.filter((p) => read(p).includes('<key>IHAPIChannel</key>'));
t('found the app Info.plists (floor 2)', withChannel.length >= 2);
for (const p of withChannel) t(p + ' carries IHContentScope', read(p).includes('<key>IHContentScope</key>') && read(p).includes('$(IH_CONTENT_SCOPE)'));

// ---- Step 9 remainder (#2280): emptying what was saved when the kind of reader changes ----
const kit = 'appApple/Packages/iHymnsKit/Sources/';
const strip = (f) => read(kit + f).replace(/\/\/.*$/gm, '');
const scope = strip('IHModels/ContentScope.swift');
const jsScope = read('appWeb/public_html/js/modules/content-scope.js');
const jsWords = (jsScope.match(/CONTENT_SCOPES = Object\.freeze\(\[([^\]]+)\]/) || [])[1] || '';
t('the two words in Swift are the two words in the PWA module',
    scope.includes('case publicDomain = "public-domain"') && scope.includes('case licensed = "licensed"')
    && jsWords.includes("'public-domain'") && jsWords.includes("'licensed'"));
t('app_status decodes contentScope', /contentScope = .*decodeIfPresent\(String\.self, forKey: \.contentScope\)/.test(strip('IHModels/AppStatus.swift')));
t('app_status carries the sign-in when there is one and never the room token (the word is about the person)', /appStatus = Endpoint\(action: "app_status", optionalAuth: true, waitsForSignIn: false, sendsRoomToken: false\)/.test(strip('IHAPI/AppStatusEndpoint.swift')));
const vm = strip('IHFeatures/AppRootViewModel+ContentScope.swift');
for (const [what, re] of [
    ['saved songs are emptied', /removeAllSavedSongs\(\)/], ['downloaded files are emptied', /removeAllCachedMedia\(\)/],
    ['the cached song list is emptied', /removeAllSongSummaries\(\)/], ['recently viewed is emptied', /recentlyViewedStore\.clear\(\)/],
    ['a first answer of public-domain empties too', /empties = decision == \.clear \|\| \(decision == \.remember && scope == \.publicDomain\)/],
    ['the Spotlight index is emptied', /spotlightIndexer\.removeAll\(\)/], ['the song list is fetched again after a change', /if empties, wanted \{ startCatalogueLoad\(\) \}/],
]) t(what, re.test(vm));
// #2602 (D-257) / #2607 (D-261): the saved sign-in is found first, and an answer is acted on only once it is known who
// is asking, and only for the person who asked.
const reader = strip('IHFeatures/AppRootViewModel+Captcha.swift');
const launch = strip('IHFeatures/AppRootViewModel+Launch.swift');
const judgeReader = (code) => /if launch\.knowsWhoIsSignedIn \{ await applyContentScope\(status\.contentScope\) \}/.test(code)
    && /appStatus = launch\.knowsWhoIsSignedIn \? status : status\.withoutContentScope\(\)/.test(code)
    && /guard session == syncMonitor\.sessionNumber, asker == askerNow else \{ return nil \}[\s\S]*appStatus = /.test(code);
t('an answer is acted on only when it is known who is signed in, and only for the person who asked', judgeReader(reader));
t('launch finds the saved sign-in, then clears if it was rejected, then asks the site',
    /restoreFromStorage\([\s\S]*?launch\.knowsWhoIsSignedIn = restoreWorked[\s\S]*?await noteReader\(\)[\s\S]*?if rejected \{ await clearContentScopeAtSignOut\(\) \}[\s\S]*?await syncAfterSignIn\([\s\S]*?await loadAppStatus\(\)/.test(launch));
// The sign-in sync moved to AppRootViewModel+MergeAsk.swift in #2300 A6; it still refreshes the user, then the answer.
const auth = strip('IHFeatures/AppRootViewModel+Auth.swift');
const signInSync = strip('IHFeatures/AppRootViewModel+MergeAsk.swift');
t('after sign-in the answer is asked for again', /await refreshCurrentUser\(\)[\s\S]{0,200}?await noteReader\(\)\s*(?:\/\/[^\n]*\s*)*if await loadAppStatus\(\) != nil \{ ContentScopeReset\.post\(\.signedIn/.test(signInSync));
t('sign-out (and account deletion) empty a licensed reader\'s saved songs', /closeOnDevice\(open[\s\S]{0,900}?await refreshAccountState\(\)\s*(?:\/\/[^\n]*\s*)*await clearContentScopeAtSignOut\(\)/.test(auth));

// ---- #2607: one reader of the site's answer, one place that acts on it, and every request says who is asking ----
const swiftFiles = execSync('git ls-files "appApple/**/*.swift"', { cwd: root }).toString().split('\n')
    .filter((f) => f && !/Tests?\//.test(f) && fs.existsSync(path.join(root, f)))
    .map((f) => [f, read(f).replace(/\/\/.*$/gm, '')]);
t('found the Swift sources (floor 100)', swiftFiles.length >= 100);
const uses = (files, re) => files.flatMap(([f, code]) => [...code.matchAll(re)].map(() => f.split('/').pop()));
const oneReader = (files) => uses(files, /\.appStatus\(/g).join() === 'AppRootViewModel+Captcha.swift';
const oneActor = (files) => uses(files, /(?<!func )\bapplyContentScope\(/g).join() === 'AppRootViewModel+Captcha.swift';
const NO_SIGN_IN = new Set(['auth_login', 'auth_email_login_request', 'auth_email_login_verify', 'auth_register',
    'auth_forgot_password', 'auth_device_code_request', 'auth_device_code_poll', 'auth_enrol_key_redeem', 'analytics_ingest']);
const withoutSignIn = (files) => {
    const bad = [];
    let n = 0;
    for (const [f, code] of files) {
        for (const m of code.matchAll(/optionalAuth:\s*false/g)) {
            const before = code.slice(0, m.index);
            const names = [...before.slice(before.lastIndexOf('Endpoint(')).matchAll(/action:\s*"([a-z_]+)"/g)];
            n++;
            if (names.length !== 1 || !NO_SIGN_IN.has(names[0][1])) bad.push(f.split('/').pop() + ':' + (names[0] ? names[0][1] : '?'));
        }
    }
    if (n < NO_SIGN_IN.size) bad.push('found only ' + n + '; the finder is broken');
    return bad;
};
const noSharedSession = (files) => files.filter(([f, code]) => f.includes('/IHFeatures/') && /URLSession\.shared\.data/.test(code)).map(([f]) => f);
t('the site status is read in one place', oneReader(swiftFiles));
t('the public-domain answer is acted on from that one place', oneActor(swiftFiles));
const bare = withoutSignIn(swiftFiles);
t('only the sign-in and counting requests go without the sign-in' + (bare.length ? ' (' + bare.join(', ') + ')' : ''), bare.length === 0);
t('no screen fetches with the shared web session (it would not say who is asking)', noSharedSession(swiftFiles).length === 0);
const live = strip('IHFeatures/AppRootViewModel+Live.swift');
const judgeLive = (code) => /APIClient\(environment: environment, holdsSongsUntilSignInIsKnown: true\)/.test(code)
    && /Task \{ await viewModel\.restoreSessionIfNeeded\(\) \}/.test(code);
t('the real app holds song requests until the sign-in is found, and starts looking at once', judgeLive(live));
const plus = (code) => swiftFiles.concat([['appApple/Packages/iHymnsKit/Sources/IHFeatures/New.swift', code]]);
t('self-test: a second reader, a second actor, a bare request and a shared session are each caught',
    !oneReader(plus('_ = try await apiClient.appStatus()')) && !oneActor(plus('await applyContentScope(x)'))
    && withoutSignIn(plus('Endpoint(action: "song_data", optionalAuth: false)')).length > 0
    && noSharedSession(plus('URLSession.shared.data(from: url)')).length > 0);
t('self-test: a live app without the gate or the lookup, and a reader without the person check, are each caught',
    !judgeLive(live.replace('holdsSongsUntilSignInIsKnown: true', 'x')) && !judgeLive(live.replace('restoreSessionIfNeeded', 'x'))
    && !judgeReader(reader.replace('asker == askerNow', 'true')));
// D-176: the server leaves the word out after a failed read. A reader of that answer must not take it as "rule off"
// and show titles: every use of the live status value is a change-only one, or falls back to the remembered word.
const liveReads = execSync('git ls-files "' + kit + '**/*.swift"', { cwd: root }).toString().split('\n').filter(Boolean)
    .flatMap((f) => read(f).replace(/\/\/.*$/gm, '').split('\n').filter((l) => /appStatus\?\.contentScope/.test(l)));
t('found the reads of the live status word (floor 2)', liveReads.length >= 2);
// `== .licensed` is safe too: a missing word there only means no extra reason to empty (sign-out, D-252).
t('each falls back to the remembered word, only watches for a change, or only adds an emptying', liveReads.every((l) =>
    /\|\| appStatus\?\.contentScope == \.licensed(?: \|\| heardOnAnswer)?$/.test(l.trim()) ||
    /appStatus\?\.contentScope \?\? (?:ContentScopeMemory\(\)|contentScopeMemory)\.load\(\)/.test(l) || /\.onChange\(of: rootViewModel\.appStatus\?\.contentScope\)/.test(l)));
t('a missing word changes nothing', /guard let next else \{ return \.none \}/.test(scope));

// ---- #2607 (D-264): nothing is written while an unlicensed person follows a service ----
const ROOM_READS = ['live_follow_poll', 'musician', 'related_songs', 'search', 'search_num', 'service_poll',
    'song_detail', 'song_links', 'work'];
const roomActions = (files) => [...new Set(files.flatMap(([, code]) => [...code.matchAll(/sendsRoomToken:\s*true/g)].map((m) => {
    const before = code.slice(0, m.index);
    return (before.slice(before.lastIndexOf('Endpoint(')).match(/action:\s*"([a-z_]+)"/) || [])[1] || '?';
})))].sort();
const onlyShownReads = (files) => roomActions(files).join() === ROOM_READS.join()
    && files.every(([, code]) => !/sendsRoomToken: Bool = true/.test(code));
t('the room key goes only on the nine reads that are shown and not kept', onlyShownReads(swiftFiles));

// Every call of `re` is inside a function that has asked first (`ask` appears between its `func` and the call).
const askedFirst = (files, re, ask) => {
    const calls = files.flatMap(([, code]) => [...code.matchAll(re)].map((m) => code.slice(code.lastIndexOf('func ', m.index), m.index)));
    return { count: calls.length, asked: calls.every((before) => ask.test(before)) };
};
const oneDoor = (files, re) => { const r = askedFirst(files, re, /guard await mayKeepSongs\(/); return r.count === 1 && r.asked; };
t('a song is written to the device in one place, after the question', oneDoor(swiftFiles, /offlineStore\.saveSongForOffline\(/g));
t('a file is written to the device in one place, after the question', oneDoor(swiftFiles, /offlineStore\.cacheMedia\(/g));

const viewsAsk = (files) => {
    const lines = files.flatMap(([, code]) => code.split('\n').filter((l) => /(?<!func )\brecordRecentlyViewed\(/.test(l)));
    const asked = files.filter(([, code]) => /(?<!func )\brecordRecentlyViewed\(/.test(code))
        .every(([, code]) => /let keeps = await rootViewModel\.mayKeepSongs\(/.test(code));
    return lines.length >= 2 && asked && lines.every((l) => /^\s*if keeps \{ rootViewModel\.recordRecentlyViewed\(\w+\) \}$/.test(l));
};
t('every "recently viewed" entry follows the question', viewsAsk(swiftFiles));
const revalidateAsks = (files) => {
    const r = askedFirst(files, /MediaCacheRevalidator\.revalidate\(/g, /guard keeps else \{ return \}/);
    return r.count === 1 && r.asked;
};
t('a saved song\'s files are refreshed only after the question', revalidateAsks(swiftFiles));
const projectedAsks = (files) => {
    const bodies = files.flatMap(([, code]) => [...code.matchAll(/func recordProjected\([^{]*\{\s*(.*)/g)].map((m) => m[1]));
    return bodies.length === 1 && /^guard await rootViewModel\.mayKeepSongs\(fromRoom: fromRoom\) else \{ return \}/.test(bodies[0]);
};
t('the TV\'s "recently shown" asks before it records', projectedAsks(swiftFiles));
// The stores behind those two are written from nowhere else.
t('the history stores are each written in one place',
    uses(swiftFiles, /recentlyViewedStore\.record\(/g).join() === 'AppRootViewModel+Activity.swift'
    && uses(swiftFiles, /usageActivityStore\.recordSongOpen\(/g).join() === 'AppRootViewModel+Activity.swift'
    && uses(swiftFiles, /\bstore\.record\(id\)/g).join() === 'TVHomeViewModel.swift');
const room = strip('IHAPI/APIClient+Room.swift');
const noRoomCache = (code, net) => /configuration\.urlCache = nil/.test(code) && /return URLSession\(configuration: configuration\)/.test(code)
    && /value\(forHTTPHeaderField: "Cookie"\) == nil \? session : roomSession/.test(net);
const net = strip('IHAPI/APIClient+Networking.swift');
t('requests with the room key use a session with no web cache', noRoomCache(room, net));

const edited = (name, from, to) => swiftFiles.map(([f, code]) => (f.endsWith(name) ? [f, code.replace(from, to)] : [f, code]));
t('self-test: another action with the key, and a default of true, are caught',
    !onlyShownReads(plus('Endpoint(action: "songs_index", sendsRoomToken: true)'))
    && !onlyShownReads(plus('sendsRoomToken: Bool = true')));
t('self-test: a second door, and a door that does not ask, are caught',
    !oneDoor(plus('func x() { offlineStore.saveSongForOffline(d) }'), /offlineStore\.saveSongForOffline\(/g)
    && !oneDoor(edited('+MediaCache.swift', /guard await mayKeepSongs\(\) else \{ throw/, 'if false { throw'), /offlineStore\.cacheMedia\(/g));
t('self-test: a view recorded, refreshed or projected without the question is caught',
    !viewsAsk(edited('SongDetailViewModel.swift', 'if keeps { rootViewModel', 'if true { rootViewModel'))
    && !revalidateAsks(edited('SongDetailViewModel.swift', 'guard keeps else { return }', ''))
    && !projectedAsks(edited('TVHomeViewModel.swift', 'guard await rootViewModel.mayKeepSongs(fromRoom: fromRoom) else { return }', '')));
t('self-test: a room session with a cache, or a sender that does not use it, is caught',
    !noRoomCache(room.replace('urlCache = nil', ''), net) && !noRoomCache(room, net.replace(': roomSession', ': session')));

console.log(failed === 0 ? '\nAll assertions passed.' : `\n${failed} FAILED`);
process.exit(failed === 0 ? 0 : 1);
