/**
 * tests/test-apple-tv-service-follow.js - guard for the TV's Live tab following a service (#2341, plan F1)
 *
 * ELI5
 * ----
 * The web follower and the Apple TV must agree on what a running service looks like, and the TV must never
 * show a song title this TV may not show. This test reads the server's code to learn every field it sends
 * a follower, and checks the Swift app reads each one. It also checks that the "Song not available" screen
 * has no way to show a title, that the position line only gets a title from a song the server marked
 * available, that the screen does not pick behaviour by reading the server's sentences, and that the TV's
 * service engine uses its own saved-state names (#1561).
 *
 * Detailed (rules #34 / #35 / #57)
 * --------------------------------
 * - Field lists come from the PHP source (`serviceMode_followerRunShape()` in includes/service_mode.php and
 *   `pdScopeFollowerSongFlag()` in includes/pd_scope.php), never from a typed list.
 * - Swift cannot be compiled in this sandbox, so the Swift side is read as text with comments stripped.
 * - Mutation proof: each rule is broken in memory and must go red (run on every execution).
 * - A known gap is allowed by EXACT count and fails when stale: TVRootView.swift still builds its engine
 *   with the default saved-state names (its owner wires `makeProjectorEngine`; then the entry must go).
 *
 *   node tests/test-apple-tv-service-follow.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { REPO, appSwiftFiles, braceBlock, read, stripSwift } from './lib/swift-source.js';

const PENDING_PLAIN_ENGINE = {};

const code = (s, blank = false) => stripSwift(s, { blankStrings: blank });
const find = (files, re) => Object.keys(files).find((f) => re.test(f));

/** Keys the server puts in a follower's run block / answer, read from the PHP source. */
export function serverFollowerKeys(phpRunSource, phpFlagSource) {
    const body = phpRunSource.match(/function serviceMode_followerRunShape[\s\S]*?\n}\n/);
    if (!body) return { error: 'cannot find serviceMode_followerRunShape in service_mode.php' };
    const keys = new Set();
    for (const m of body[0].matchAll(/'(\w+)'\s*=>/g)) keys.add(m[1]);
    for (const m of body[0].matchAll(/\$out\['(\w+)'\]/g)) keys.add(m[1]);
    const flag = phpFlagSource.match(/function pdScopeFollowerSongFlag[\s\S]*?\n}\n/);
    const top = new Set();
    if (flag) for (const m of flag[0].matchAll(/'(\w+)'\s*=>/g)) top.add(m[1]);
    return { run: [...keys], top: [...top] };
}

export function check(files, php) {
    const problems = [];
    const named = (re) => find(files, re);
    const runF = named(/\/IHModels\/ServiceRun\.swift$/);
    const syncF = named(/\/IHModels\/LiveSync\.swift$/);
    const decF = named(/\/IHAPI\/LiveSyncDecoding\.swift$/);
    const coordF = named(/\/TVServiceFollowCoordinator\.swift$/);
    const viewF = named(/\/TVServiceFollowView\.swift$/);
    const cueF = named(/\/ProjectionCueCardView\.swift$/);
    const redF = named(/\/IHLive\/ServerLive\/LiveFollowerReducer\.swift$/);
    for (const [n, f] of [['ServiceRun.swift', runF], ['LiveSync.swift', syncF], ['LiveSyncDecoding.swift', decF], ['TVServiceFollowCoordinator.swift', coordF],
        ['TVServiceFollowView.swift', viewF], ['ProjectionCueCardView.swift', cueF], ['LiveFollowerReducer.swift', redF]]) {
        if (!f) problems.push(`${n} is missing`);
    }
    if (problems.length) return problems;

    // 1. every field the server sends a follower is read by Swift
    const keys = serverFollowerKeys(php.service, php.pd);
    if (keys.error) return [keys.error];
    if (keys.run.length < 8) problems.push(`only ${keys.run.length} run keys found in PHP; the reader is broken`);
    if (!keys.top.includes('songUnavailable')) problems.push('pdScopeFollowerSongFlag no longer sends songUnavailable (or the reader is broken)');
    const runCode = code(files[runF]);
    for (const k of keys.run) if (!new RegExp(`\\b${k}\\b`).test(runCode)) problems.push(`ServiceRun.swift never reads the server field "${k}"`);
    for (const k of keys.top) {
        if (!new RegExp(`\\b${k}\\b`).test(code(files[decF]))) problems.push(`LiveSyncDecoding.swift never reads the server field "${k}"`);
        if (!new RegExp(`\\b${k}\\b`).test(code(files[redF]))) problems.push(`LiveFollowerReducer.swift drops the server field "${k}"`);
    }
    if (!/try\?\s*c\.decodeIfPresent\(ServiceRun\.self/.test(code(files[syncF]))) problems.push('LiveBroadcastState must read run with try? so an odd block never fails a poll');

    // 2. a title only from a song the server marked available
    if (!/available\s*&&\s*!title\.isEmpty\s*\?\s*title\s*:\s*nil/.test(runCode)) problems.push('ServiceRun.swift no longer keeps a song title only when available is true');
    if (/case \.song\(let title\)\?/.test(runCode) && !/case \.song\(let title\?\)/.test(runCode)) problems.push('the position line may take a title from a song with no title check');

    // 3. the "Song not available" screen cannot show a title or an id
    // Only the struct that DRAWS the words is checked (other files mention the phrase in comments or constants).
    let drawn = 0;
    for (const f of Object.keys(files)) {
        const c = code(files[f], false);
        const at = c.indexOf('Text("Song not available")');
        if (at < 0) continue;
        drawn++;
        const heads = [...c.slice(0, at).matchAll(/\bstruct\s+\w+[^{]*\{/g)];
        const head = heads[heads.length - 1];
        const block = head ? braceBlock(c, head.index + head[0].length - 1) : null;
        if (!block || block.end < at) { problems.push(`${f}: cannot find the struct that draws "Song not available"`); continue; }
        const m = stripSwift(block.text, { blankStrings: true }).match(/\b(?:SongDetail|SongID|songId|title|number|songbook\w*)\b/);
        if (m) problems.push(`${f}: the "Song not available" screen can reach a song (${m[0]})`);
    }
    if (!drawn) problems.push('no screen draws "Song not available"');

    // 4. the follower code branches on reason words / flags, never on a server sentence
    for (const f of [coordF, viewF, runF, named(/\/TVServiceFollowBridge\.swift$/)].filter(Boolean)) {
        const c = code(files[f]);
        if (/\.localizedDescription\b/.test(c)) problems.push(`${f}: reads an error sentence (.localizedDescription)`);
        if (/\.contains\(\s*"[^"]*\s[^"]*"\s*\)/.test(c)) problems.push(`${f}: matches text containing a sentence`);
    }

    // 5. the old lyrics go at once when the server says the song is unavailable
    const coord = code(files[coordF]);
    if (!/if snapshot\.songUnavailable\s*\{\s*projectionViewModel\.clearSong\(\)/.test(coord)) problems.push('a server songUnavailable no longer clears the old lyrics and stops');
    if (!/ServiceRunOrderChange\.notice\(/.test(coord)) problems.push('the coordinator no longer raises the "Order changed" notice');

    // 6. a blackout or logo hides the strip, cue card and notice; VoiceOver hears step changes
    const view = code(files[viewF]);
    if (!/state != \.blackout && state != \.logo/.test(view)) problems.push('the Live tab can draw service layers over a blackout or the logo');
    if (!/AccessibilityNotification\.Announcement\(newValue\.text\)/.test(view)) problems.push('a change of step is not announced to VoiceOver');

    // 7. the TV's engine uses its own saved-state names (#1561)
    if (!/ServiceModeEngine\(apiClient:\s*apiClient,\s*persistence:\s*\.projector\)/.test(coord)) problems.push('makeProjectorEngine does not use LiveSyncPersistence.projector');
    const seen = {};
    for (const f of Object.keys(files)) {
        if (/(^|\/)(Tests|UITests)\//.test(f) || !/\/TV[A-Za-z]*\.swift$/.test(f)) continue;
        const n = [...code(files[f]).matchAll(/ServiceModeEngine\(\s*apiClient:[^)]*\)/g)].filter((m) => !/persistence:\s*\.projector|makeProjectorEngine/.test(m[0])).length;
        if (n) seen[path.basename(f)] = n;
    }
    for (const [file, n] of Object.entries(seen)) {
        if ((PENDING_PLAIN_ENGINE[file] ?? 0) !== n) problems.push(`${file}: builds a ServiceModeEngine with the default saved-state names (${n}); use TVServiceFollowCoordinator.makeProjectorEngine (#1561)`);
    }
    for (const [file, n] of Object.entries(PENDING_PLAIN_ENGINE)) {
        if (seen[file] !== n) problems.push(`${file}: the pending #1561 entry is stale (found ${seen[file] ?? 0}, listed ${n}); remove it from PENDING_PLAIN_ENGINE`);
    }
    return problems;
}

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));
const phpSources = () => ({
    service: fs.readFileSync(path.join(REPO, 'appWeb/public_html/includes/service_mode.php'), 'utf8'),
    pd: fs.readFileSync(path.join(REPO, 'appWeb/public_html/includes/pd_scope.php'), 'utf8'),
});

if (process.argv[1] && process.argv[1].endsWith('test-apple-tv-service-follow.js')) {
    const real = load();
    const php = phpSources();
    let failures = 0;
    const say = (ok, m) => { if (!ok) failures++; console.log((ok ? '  ok  ' : '  FAIL ') + m); };
    const found = check(real, php);
    say(found.length === 0, 'the TV follower reads every server field, hides hidden titles and keeps its own saved state');
    found.forEach((p) => say(false, p));

    const f = (re) => find(real, re);
    const runF = f(/ServiceRun\.swift$/), syncF = f(/IHModels\/LiveSync\.swift$/), decF = f(/LiveSyncDecoding\.swift$/), coordF = f(/TVServiceFollowCoordinator\.swift$/);
    const viewF = f(/TVServiceFollowView\.swift$/), cueF = f(/ProjectionCueCardView\.swift$/), redF = f(/LiveFollowerReducer\.swift$/), rootF = f(/TVRootView\.swift$/);
    const m = (file, fn) => ({ ...real, [file]: fn(real[file]) });
    const phpMut = (key, fn) => ({ ...php, [key]: fn(php[key]) });
    const cases = [
        ['server adds a run field Swift does not read', real, phpMut('service', (s) => s.replace("'showOrder' => !array_key_exists('showOrder', $run) || (bool)$run['showOrder'],\n    ];\n    $cur", "'showOrder' => !array_key_exists('showOrder', $run) || (bool)$run['showOrder'],\n        'newField' => 1,\n    ];\n    $cur")), /never reads the server field "newField"/],
        ['songUnavailable dropped from the reducer', m(redF, (s) => s.replaceAll('songUnavailable', 'other')), /drops the server field "songUnavailable"/],
        ['songUnavailable dropped from the decoder', m(decF, (s) => s.replaceAll('songUnavailable', 'other')), /never reads the server field "songUnavailable"/],
        ['run decoded without try?', m(syncF, (s) => s.replace('try? c.decodeIfPresent(ServiceRun.self', 'try c.decodeIfPresent(ServiceRun.self')), /try\?/],
        ['hidden title kept', m(runF, (s) => s.replace('available && !title.isEmpty ? title : nil', 'title')), /only when available is true/],
        ['unavailable screen takes a title', m(cueF, (s) => s.replace('public init(style: ProjectionStyle = .tv) { self.style = style }', 'let title: String = ""\n    public init(style: ProjectionStyle = .tv) { self.style = style }\n    var shown: String { title }')), /can reach a song/],
        ['an error sentence is read', m(coordF, (s) => s + '\nfunc g(_ e: Error) { _ = e.localizedDescription }\n'), /error sentence/],
        ['a sentence is matched', m(viewF, (s) => s + '\nlet z = "x".contains("not found")\n'), /sentence/],
        ['old lyrics stay up', m(coordF, (s) => s.replace('projectionViewModel.clearSong()\n            isSongUnavailable = true\n            songNotice = nil', 'isSongUnavailable = true\n            songNotice = nil')), /no longer clears/],
        ['notice removed', m(coordF, (s) => s.replace('ServiceRunOrderChange.notice(', 'nothing(')), /Order changed/],
        ['layers over a blackout', m(viewF, (s) => s.replace('state != .blackout && state != .logo', 'true')), /blackout or the logo/],
        ['no VoiceOver announcement', m(viewF, (s) => s.replace('newValue.text', 'newValue.text.lowercased()')), /VoiceOver/],
        ['projector engine on default names', m(coordF, (s) => s.replace('persistence: .projector', 'persistence: .standard')), /LiveSyncPersistence\.projector/],
        ['a new plain engine elsewhere', m(coordF, (s) => s + '\nlet e2 = ServiceModeEngine(apiClient: x)\n'), /default saved-state names/],
        ['root view builds a plain engine again', m(rootF, (s) => s.replaceAll('TVServiceFollowCoordinator.makeProjectorEngine(apiClient: viewModel.apiClient)', 'ServiceModeEngine(apiClient: viewModel.apiClient)')), /default saved-state names/],
    ];
    for (const [name, files, expectOrPhp, maybe] of cases) {
        const usePhp = maybe ? expectOrPhp : php;
        const expect = maybe ?? expectOrPhp;
        say(check(files, usePhp).some((p) => expect.test(p)), `mutation caught: ${name}`);
    }
    say(check(m(coordF, (s) => s + '\n// ServiceModeEngine(apiClient: x) localizedDescription contains("a b")\n'), php).length === 0, 'a comment mentioning them is ignored');
    console.log(failures ? `\n${failures} failed` : '\nall passed');
    process.exit(failures ? 1 : 0);
}
