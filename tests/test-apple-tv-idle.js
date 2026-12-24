/**
 * tests/test-apple-tv-idle.js - guard for keep-awake and the idle screen on the Apple TV (#2342, plan I1)
 *
 * ELI5
 * ----
 * The TV must stay awake while a song or a service is up and must always let go again when the screen is
 * left, the app goes to the background, or someone signs out. The quiet idle screen must never be able to
 * show a song name, and must stand still when Reduce Motion is on. This test reads the Swift source (it
 * cannot be compiled here) and checks those promises, then breaks each one in memory to prove it goes red.
 *
 * Detailed (rules #34 / #35 / #57 / #60)
 * --------------------------------------
 * - Files come from the tree (`appSwiftFiles()`), comments stripped. Nothing is a typed file list except
 *   the four named screens whose behaviour is checked.
 * - "Every hold has a release": any non-test file that calls `.hold(` must also call `.release(` AND, if it is a
 *   SwiftUI screen, release on disappear and on `ihContentScopeDidReset` (sign-out / scope change).
 * - The raw platform switch (`isIdleTimerDisabled`) appears only in ServiceKeepAwake.swift, so two screens
 *   cannot switch each other off behind the ledger's back.
 * - TVIdleView takes no song, title or user input and uses Reduce Motion and text styles only.
 *
 *   node tests/test-apple-tv-idle.js
 */
import { appSwiftFiles, read, stripSwift } from './lib/swift-source.js';

const code = (s) => stripSwift(s, { blankStrings: true });
const find = (files, re) => Object.keys(files).find((f) => re.test(f));

export function check(files) {
    const problems = [];
    const viewF = find(files, /\/TVIdleView\.swift$/);
    const polF = find(files, /\/TVIdlePolicy\.swift$/);
    const keepF = find(files, /\/ServiceKeepAwake\.swift$/);
    const projF = find(files, /\/ProjectionSceneView\.swift$/);
    const followF = find(files, /\/TVServiceFollowView\.swift$/);
    for (const [n, f] of [['TVIdleView.swift', viewF], ['TVIdlePolicy.swift', polF], ['ServiceKeepAwake.swift', keepF], ['ProjectionSceneView.swift', projF], ['TVServiceFollowView.swift', followF]]) {
        if (!f) problems.push(`${n} is missing`);
    }
    if (problems.length) return problems;
    const c = Object.fromEntries(Object.entries(files).map(([k, v]) => [k, code(v)]));

    // 1. Every place that holds also releases; screens release on leaving and on sign-out / scope change.
    for (const [f, src] of Object.entries(c)) {
        if (/Tests\//.test(f)) continue;
        const holds = /\.hold\(/.test(src) || /\bTVIdleController\(/.test(src);
        if (!holds) continue;
        if (!/\.release\(/.test(src)) problems.push(`${f} holds the screen awake but never releases it`);
        const isScreen = /:\s*View\b/.test(src);
        if (isScreen) {
            if (!/\.onDisappear\s*\{[^}]*(release)/.test(src)) problems.push(`${f} does not release when the screen is left`);
            if (!/ihContentScopeDidReset/.test(src)) problems.push(`${f} does not release on sign-out or a change of what the TV may show`);
            if (!/scenePhase/.test(src)) problems.push(`${f} does not react to the app going to the background`);
        }
    }
    if (!/TVIdleController\(/.test(c[projF])) problems.push('the Project screen no longer uses the idle controller');
    if (!/\.hold\(/.test(c[followF])) problems.push('the Live screen no longer holds the TV awake while following');

    // 2. The raw switch lives in one file only.
    for (const [f, src] of Object.entries(c)) {
        if (f !== keepF && /isIdleTimerDisabled/.test(src)) problems.push(`${f} switches the screen-awake flag directly; use the ledger`);
    }

    // 3. The Live screen holds only while following.
    const sync = c[followF].match(/func syncAwake\(\)[\s\S]*?\n    }\n/);
    if (!sync || !/isFollowingNow/.test(sync[0]) || !/hold\(/.test(sync[0]) || !/release\(/.test(sync[0])) problems.push('the Live screen must hold only while following and release otherwise');

    // 4. The numbers from the plan: five minutes to the quiet screen, four hours for a forgotten song.
    if (!/idleScreenDelay[^=]*=\s*5\s*\*\s*60\b/.test(c[polF])) problems.push('the idle delay is no longer five minutes');
    if (!/songHoldLimit[^=]*=\s*4\s*\*\s*60\s*\*\s*60\b/.test(c[polF])) problems.push('the forgotten-song limit is no longer four hours');
    if (!/isFollowing\s*\{\s*return[^}]*holdAwake:\s*true[^}]*showIdleScreen:\s*false/.test(c[polF])) problems.push('following a service must always stay awake and never idle');

    // 5. The idle screen: no song data, Reduce Motion honoured, text styles not fixed sizes, wakes on a button.
    const v = c[viewF];
    if (/\b(song|Song|title|songId|SongDetail|SongSummary|user|User|email|church|Church)\b/.test(v.replace(/accessibilityLabel\([^)]*\)/g, ''))) problems.push('the idle screen can reach song, user or church data');
    if (!/accessibilityReduceMotion/.test(v)) problems.push('the idle screen ignores Reduce Motion');
    if (/\.font\(\.system\(size/.test(v)) problems.push('the idle screen uses a fixed font size, not a text style');
    if (!/accessibilityLabel/.test(viewF && files[viewF])) problems.push('the idle screen has no accessibility label');
    if (!/onMoveCommand/.test(v) || !/onTapGesture/.test(v) || !/onExitCommand/.test(v)) problems.push('the idle screen does not wake on every button');
    // Play/Pause is owned by the one press view (a projection rule), which must wake the idle screen.
    if (!/onPress:\s*\{\s*idle\.noteInput\(\)/.test(c[projF])) problems.push('the idle screen does not wake on every button (Play/Pause must wake it through the press view)');
    if (!/TVIdleView\(/.test(c[projF])) problems.push('the Project screen never shows the idle screen');
    return problems;
}

const load = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));

if (process.argv[1] && process.argv[1].endsWith('test-apple-tv-idle.js')) {
    const real = load();
    let failures = 0;
    const say = (ok, m) => { if (!ok) failures++; console.log((ok ? '  ok  ' : '  FAIL ') + m); };
    const found = check(real);
    say(found.length === 0, 'keep-awake always lets go, the idle screen shows no personal data and honours Reduce Motion');
    found.forEach((p) => say(false, p));

    const f = (re) => find(real, re);
    const viewF = f(/TVIdleView\.swift$/), polF = f(/TVIdlePolicy\.swift$/), keepF = f(/ServiceKeepAwake\.swift$/), projF = f(/ProjectionSceneView\.swift$/), followF = f(/TVServiceFollowView\.swift$/);
    const m = (file, fn) => ({ ...real, [file]: fn(real[file]) });
    const cases = [
        ['follow screen never releases', m(followF, (s) => s.replaceAll('.release(', '.nothing(')), /never releases/],
        ['follow screen keeps holding after leaving', m(followF, (s) => s.replace('.onDisappear { coordinator.setSurfaceVisible(false); KeepAwakeLedger.shared.release(Self.awakeOwner) }', '.onDisappear { coordinator.setSurfaceVisible(false) }')), /left/],
        ['sign-out not handled on the Project screen', m(projF, (s) => s.replaceAll('ihContentScopeDidReset', 'otherName')), /sign-out/],
        ['background not handled on the Live screen', m(followF, (s) => s.replaceAll('scenePhase', 'phase')), /background/],
        ['a view switches the flag itself', m(projF, (s) => s + '\nlet x = UIApplication.shared.isIdleTimerDisabled\n'), /directly/],
        ['live screen holds even when not following', m(followF, (s) => s.replace('if isFollowingNow && scenePhase == .active {', 'if scenePhase == .active {')), /only while following/],
        ['idle delay changed', m(polF, (s) => s.replace('5 * 60', '1 * 60')), /five minutes/],
        ['four-hour limit changed', m(polF, (s) => s.replace('4 * 60 * 60', '40 * 60 * 60')), /four hours/],
        ['following may idle', m(polF, (s) => s.replace('if isFollowing { return Decision(holdAwake: true, showIdleScreen: false) }', 'if isFollowing { return Decision(holdAwake: true, showIdleScreen: true) }')), /always stay awake/],
        ['idle screen shows a song title', m(viewF, (s) => s.replace('Text("iHymns")', 'Text(song.title)')), /song, user or church/],
        ['idle screen ignores Reduce Motion', m(viewF, (s) => s.replaceAll('accessibilityReduceMotion', 'other')), /Reduce Motion/],
        ['idle screen uses a fixed size', m(viewF, (s) => s.replace('.font(.largeTitle.bold())', '.font(.system(size: 90))')), /fixed font size/],
        ['idle screen has no label', m(viewF, (s) => s.replace('.accessibilityLabel(', '.accessibilityHint(')), /accessibility label/],
        ['idle screen does not wake on Play/Pause', m(projF, (s) => s.replace('onPress: { idle.noteInput(); ', 'onPress: { ')), /every button/],
        ['idle screen does not wake on a swipe', m(viewF, (s) => s.replace('.onMoveCommand { _ in onWake() }', '')), /every button/],
        ['project screen never shows it', m(projF, (s) => s.replace('TVIdleView(', 'EmptyView(')), /never shows the idle screen/],
        ['project screen drops the controller', m(projF, (s) => s.replaceAll('TVIdleController(', 'Other(')), /no longer uses the idle controller/],
    ];
    for (const [name, files, expect] of cases) say(check(files).some((p) => expect.test(p)), `mutation caught: ${name}`);
    say(check(m(followF, (s) => s + '\n// isIdleTimerDisabled .hold( song.title\n')).length === 0, 'a comment mentioning them is ignored');
    console.log(failures ? `\n${failures} failed` : '\nall passed');
    process.exit(failures ? 1 : 0);
}
