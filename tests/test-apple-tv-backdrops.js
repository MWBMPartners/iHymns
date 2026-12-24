/**
 * tests/test-apple-tv-backdrops.js - guard for the TV backdrops and the church logo (#2338, plan L2, D-043)
 *
 * ELI5
 * ----
 * The big screen can sit on black or on a few other backdrops, and while it follows a church's service it
 * can show that church's logo. Three things must stay true: (1) every backdrop is checked for readability
 * (a backdrop added without a contrast test must fail the build), (2) the phone menu and the TV draw from
 * the SAME list of backdrops, and (3) the logo can only ever be loaded from the app's own server, never
 * from a bad address, and is gone the moment the TV leaves the service. This test reads the Swift source
 * (it cannot be compiled here) and checks those, then breaks each one in memory to prove it goes red.
 *
 * Detailed (rules #34 / #35 / #42 / #57 / #60)
 * --------------------------------------------
 * - Backdrops are DERIVED from the enum (`case` lines of `ProjectionBackdrop`), never from a typed list.
 * - The contrast test must list backdrops from `ProjectionBackdrop.allCases` x `IHProjectionColourSet.allCases`
 *   and demand at least 7.0; a test that names backdrops one by one fails, because a new one would slip past it.
 * - Backdrop colour numbers (`IHRGB(`) live only under `IHDesign/`; screen files take colours from palettes.
 * - The corner mark is OFF by default (setting key default `false`, canvas parameter default `false`).
 * - A light backdrop gets the light picture or none (`logoURL(for:)`); the brand is resolved only through
 *   `ProjectionChurchBrand.resolve`, which checks host, scheme and port; the wire type requires `/org-logo?`,
 *   `image/png`, and bans `.php` and other hosts.
 * - The coordinator clears the brand when joining and on `.left`, and sets it only from `info.orgBranding`.
 *
 *   node tests/test-apple-tv-backdrops.js
 */
import { appSwiftFiles, read, stripSwift, swiftFiles } from './lib/swift-source.js';

const code = (s) => stripSwift(s, { blankStrings: true });
const find = (files, re) => Object.keys(files).find((f) => re.test(f));

/** The backdrop names, read from the enum body. */
export function backdropCases(src) {
    const body = code(src).match(/enum\s+ProjectionBackdrop\b[^{]*\{([\s\S]*?)\n\}/);
    if (!body) return [];
    const names = [];
    for (const m of body[1].matchAll(/^ {4}case\s+(.+)$/gm)) {
        for (const part of m[1].split(',')) {
            const n = part.trim().replace(/`/g, '').split(/[\s(=]/)[0];
            if (n) names.push(n);
        }
    }
    return names;
}

export function check(files, tests) {
    const problems = [];
    const enumF = find(files, /\/IHDesign\/ProjectionBackdrop\.swift$/);
    const canvasF = find(files, /\/ProjectionCanvasView\.swift$/);
    const cueF = find(files, /\/ProjectionCueCardView\.swift$/);
    const brandF = find(files, /\/ProjectionChurchBrand\.swift$/);
    const coordF = find(files, /\/TVServiceFollowCoordinator\.swift$/);
    const followF = find(files, /\/TVServiceFollowView\.swift$/);
    const sceneF = find(files, /\/ProjectionSceneView\.swift$/);
    const menuF = find(files, /\/RemoteControlSurfaceView\.swift$/);
    const settingsF = find(files, /\/TVChurchLogoSettings\.swift$/);
    const modelF = find(files, /\/IHModels\/LiveSync\.swift$/);
    const tvSettingsF = find(files, /\/TVSettingsRemoteView\.swift$/);
    for (const [n, f] of [['ProjectionBackdrop.swift (in IHDesign)', enumF], ['ProjectionCanvasView.swift', canvasF], ['ProjectionCueCardView.swift', cueF],
        ['ProjectionChurchBrand.swift', brandF], ['TVServiceFollowCoordinator.swift', coordF], ['TVServiceFollowView.swift', followF],
        ['ProjectionSceneView.swift', sceneF], ['RemoteControlSurfaceView.swift', menuF], ['TVChurchLogoSettings.swift', settingsF],
        ['IHModels/LiveSync.swift', modelF], ['TVSettingsRemoteView.swift', tvSettingsF]]) {
        if (!f) problems.push(`${n} is missing`);
    }
    if (problems.length) return problems;
    const c = Object.fromEntries(Object.entries(files).map(([k, v]) => [k, code(v)]));

    // 1. Backdrops: derived from the enum; black default, at least one light, at least three in all.
    const cases = backdropCases(files[enumF]);
    if (cases.length < 3) problems.push(`only ${cases.length} backdrop(s) found in the enum (need black plus two or three more); parser anchor moved?`);
    if (!cases.includes('default')) problems.push('there is no black default backdrop');
    if (!/var\s+isLight\s*:\s*Bool/.test(c[enumF]) || !/case\s+light\b/.test(c[enumF])) problems.push('there is no light backdrop');
    if (!/:\s*String\s*,[^{]*CaseIterable/.test(c[enumF].match(/enum\s+ProjectionBackdrop[^{]*/)?.[0] ?? '')) problems.push('ProjectionBackdrop is not a String enum that is CaseIterable (the lists would be typed by hand)');
    for (const name of cases) {
        // every backdrop must have a page colour: the `background` switch names each case (or uses default:)
        const bg = c[enumF].match(/var\s+background\s*:\s*IHRGB\s*\{([\s\S]*?)\n    \}/);
        if (!bg) { problems.push('ProjectionBackdrop.background is missing'); break; }
        if (!new RegExp(`\\.${name}\\b`).test(bg[1])) problems.push(`backdrop "${name}" has no page colour in ProjectionBackdrop.background`);
    }

    // 2. The contrast test lists backdrops from the enum, with the 7:1 bar.
    const testF = Object.keys(tests).find((f) => /ProjectionBackdropTests\.swift$/.test(f));
    if (!testF) problems.push('ProjectionBackdropTests.swift (the contrast test for every backdrop) is missing');
    else {
        const t = code(tests[testF]);
        if (!/ProjectionBackdrop\.allCases/.test(t)) problems.push('the backdrop contrast test does not list backdrops from ProjectionBackdrop.allCases');
        if (!/IHProjectionColourSet\.allCases/.test(t)) problems.push('the backdrop contrast test does not cover every colour set (IHProjectionColourSet.allCases)');
        if (!/contrast\([^)]*\)\s*>=\s*7(\.0)?\b/.test(t)) problems.push('the backdrop contrast test does not demand 7:1');
        if (/arguments:\s*\[[^\]]*\.(default|warm|cool|light)\b/.test(t)) problems.push('the backdrop contrast test names backdrops one by one; a new one would slip past it');
    }

    // 3. Colour numbers only in IHDesign; screens use palettes.
    for (const f of Object.keys(files)) {
        if (/\/IHDesign\//.test(f)) continue;
        if (/\bIHRGB\(\s*[\d.]/.test(c[f]) && /\/(IHFeatures|IHModels|IHAPI)\//.test(f)) problems.push(`${f}: types a colour (IHRGB numbers); backdrop colours live only in IHDesign`);
    }

    // 4. Palette: canvas and cue cards take the backdrop through the style.
    for (const f of [canvasF, cueF]) {
        if (!/style\.palette\(increaseContrast:/.test(c[f])) problems.push(`${f}: does not take its colours from style.palette(increaseContrast:), so the backdrop would be ignored`);
    }
    if (!/backdrop:\s*ProjectionBackdrop\(themeHint:\s*\w+\.appearanceThemeHint\)/.test(c[sceneF].replace(/\s+/g, ' '))) problems.push('the Project screen does not draw the backdrop the phone chose (appearanceThemeHint)');
    if (!/backdrop:\s*ProjectionBackdrop\(themeHint:\s*\w+\.appearanceThemeHint\)/.test(c[followF].replace(/\s+/g, ' '))) problems.push('the Live screen does not draw the backdrop the phone chose (appearanceThemeHint)');
    if (!/ProjectionCueCardView\([^)]*style:\s*followStyle/.test(c[followF]) || !/ProjectionSongUnavailableView\(style:\s*followStyle/.test(c[followF])) problems.push('the cue card or the "Song not available" card ignores the backdrop');

    // 5. The phone menu draws from the same list.
    if (!/ProjectionBackdrop\.allCases/.test(c[menuF])) problems.push('the phone theme menu does not draw from ProjectionBackdrop.allCases');
    if (/themeOptions\s*=\s*\[\s*"/.test(c[menuF].replace(/\s+/g, ' ')) && !/ProjectionBackdrop\.allCases/.test(c[menuF])) problems.push('the phone theme menu has a typed list of themes');

    // 6. The corner mark is off by default and lives outside the lyric area.
    if (!/@AppStorage\(TVChurchLogoSettings\.cornerMarkKey\)\s+private\s+var\s+\w+\s*=\s*false/.test(c[followF])) problems.push('the corner mark is not off by default on the Live screen');
    if (!/@AppStorage\(TVChurchLogoSettings\.cornerMarkKey\)\s+private\s+var\s+\w+\s*=\s*false/.test(c[settingsF])) problems.push('the corner mark setting row does not default to off');
    if (!/showsCornerMark:\s*Bool\s*=\s*false/.test(c[canvasF])) problems.push('the canvas corner mark parameter does not default to off');
    if (!/\.overlay\(alignment:\s*\.topTrailing\)\s*\{\s*cornerMark\s*\}/.test(c[canvasF])) problems.push('the corner mark is not an overlay in the top corner (it could sit in the lyric area)');
    if (!/TVChurchLogoToggleRow\(\)/.test(c[tvSettingsF])) problems.push('Settings has no corner-mark row');
    if (!/\.accessibilityHidden\(true\)/.test(c[canvasF])) problems.push('the church logo is not hidden from VoiceOver');

    // 7. A light backdrop never gets the dark picture; the brand is host-checked.
    if (!/backdrop\.isLight\s*\?\s*lightLogoURL\s*:\s*darkLogoURL/.test(c[brandF])) problems.push('ProjectionChurchBrand.logoURL(for:) no longer keeps the dark picture off a light backdrop');
    if (!/url\.host\s*==\s*base\.host/.test(c[brandF]) || !/url\.scheme\s*==\s*base\.scheme/.test(c[brandF])) problems.push('ProjectionChurchBrand.resolve no longer checks the picture is on the app\'s own host and scheme');
    if (!/isAcceptable\(path:/.test(c[brandF])) problems.push('ProjectionChurchBrand.resolve does not use ServiceOrgLogo.isAcceptable');
    for (const f of [canvasF, followF, sceneF]) {
        if (/AsyncImage\(/.test(c[f]) && !/churchBrand\?\.logoURL\(for:/.test(c[f])) problems.push(`${f}: loads an image from something other than the church brand`);
    }
    const model = stripSwift(files[modelF]); // strings kept: the address rules are in them
    if (!/hasPrefix\("\/org-logo\?"\)/.test(model)) problems.push('ServiceOrgLogo no longer requires the /org-logo? address');
    if (!/contains\("\.php"\)/.test(model)) problems.push('ServiceOrgLogo no longer refuses a .php address');
    if (!/contains\("[:]\/\/"\)/.test(model)) problems.push('ServiceOrgLogo no longer refuses an address with a scheme');
    if (!/type\s*==\s*"image\/png"/.test(model)) problems.push('ServiceOrgLogo no longer requires image/png (the TV is not assumed to draw SVG)');

    // 8. The coordinator only shows the brand while following.
    const coord = c[coordF];
    if (!/ProjectionChurchBrand\.resolve\(\s*info\.orgBranding/.test(coord)) problems.push('the coordinator does not take the brand from the join reply (info.orgBranding)');
    if (!/case \.left:[\s\S]*?churchBrand\s*=\s*nil/.test(coord)) problems.push('the coordinator does not clear the church brand when the TV leaves');
    const joinBody = coord.match(/func join\(code[\s\S]*?\n    \}\n/)?.[0] ?? '';
    if (!/churchBrand\s*=\s*nil[\s\S]*?engine\.join\(/.test(joinBody)) problems.push('the coordinator does not clear the church brand when a new join starts');
    if ((coord.match(/churchBrand\s*=/g) || []).length !== 3) problems.push('churchBrand is assigned somewhere other than join, join-start and leave');
    return problems;
}

const loadApp = () => Object.fromEntries(appSwiftFiles().map((f) => [f, read(f)]));
const loadTests = () => Object.fromEntries(swiftFiles().filter((f) => /\/Tests\//.test(f) && /ProjectionBackdropTests\.swift$/.test(f)).map((f) => [f, read(f)]));

if (process.argv[1] && process.argv[1].endsWith('test-apple-tv-backdrops.js')) {
    const real = loadApp();
    const tests = loadTests();
    let failures = 0;
    const say = (ok, m) => { if (!ok) failures++; console.log((ok ? '  ok  ' : '  FAIL ') + m); };
    const found = check(real, tests);
    say(found.length === 0, 'every backdrop is contrast-tested, the phone menu uses the same list, and the church logo is host-checked and short-lived');
    found.forEach((p) => say(false, p));
    const cases = backdropCases(real[find(real, /ProjectionBackdrop\.swift$/)]);
    say(cases.length >= 3 && cases.includes('light'), `backdrops derived from the enum: ${cases.join(', ')}`);

    const f = (re) => find(real, re);
    const enumF = f(/IHDesign\/ProjectionBackdrop\.swift$/), canvasF = f(/ProjectionCanvasView\.swift$/), brandF = f(/ProjectionChurchBrand\.swift$/), coordF = f(/TVServiceFollowCoordinator\.swift$/);
    const followF = f(/TVServiceFollowView\.swift$/), menuF = f(/RemoteControlSurfaceView\.swift$/), modelF = f(/IHModels\/LiveSync\.swift$/), cueF = f(/ProjectionCueCardView\.swift$/), settingsF = f(/TVChurchLogoSettings\.swift$/);
    const testF = Object.keys(tests)[0];
    const m = (file, fn) => ({ ...real, [file]: fn(real[file]) });
    const mt = (fn) => ({ [testF]: fn(tests[testF]) });
    const cases2 = [
        ['a new backdrop with no page colour', check(m(enumF, (s) => s.replace('    case light\n', '    case light\n    case sepia\n')), tests), /sepia.*no page colour/],
        ['contrast test no longer lists from the enum', check(real, mt((s) => s.replaceAll('ProjectionBackdrop.allCases', '[.default]'))), /does not list backdrops from ProjectionBackdrop.allCases/],
        ['contrast test names backdrops by hand', check(real, mt((s) => s.replace('arguments: ProjectionBackdrop.allCases, IHProjectionColourSet.allCases', 'arguments: [ProjectionBackdrop.default, .warm], IHProjectionColourSet.allCases'))), /one by one/],
        ['contrast test drops the colour sets', check(real, mt((s) => s.replaceAll('IHProjectionColourSet.allCases', '[.standard]'))), /does not cover every colour set/],
        ['contrast test lowers the bar', check(real, mt((s) => s.replace('>= 7.0', '>= 3.0'))), /does not demand 7:1/],
        ['contrast test deleted', check(real, {}), /contrast test for every backdrop\) is missing/],
        ['enum no longer CaseIterable', check(m(enumF, (s) => s.replace('Sendable, CaseIterable, Equatable', 'Sendable, Equatable')), tests), /CaseIterable/],
        ['no light backdrop', check(m(enumF, (s) => s.replaceAll('isLight', 'isPale')), tests), /no light backdrop/],
        ['a colour typed in a screen file', check(m(canvasF, (s) => s + '\nlet x = IHRGB(0.5, 0.5, 0.5)\n'), tests), /types a colour/],
        ['canvas ignores the backdrop', check(m(canvasF, (s) => s.replace('style.palette(increaseContrast:', 'IHProjectionPalette.palette(for: .standard, x:')), tests), /ignored/],
        ['cue card ignores the backdrop', check(m(cueF, (s) => s.replaceAll('style.palette(increaseContrast:', 'IHProjectionPalette.palette(for: .standard, x:')), tests), /ignored/],
        ['live screen ignores the phone choice', check(m(followF, (s) => s.replace('ProjectionBackdrop(themeHint: projectionViewModel.appearanceThemeHint)', '.default')), tests), /Live screen does not draw the backdrop/],
        ['cue card not given the style', check(m(followF, (s) => s.replace('style: followStyle)', 'style: .tv)')), tests), /ignores the backdrop/],
        ['phone menu typed list', check(m(menuF, (s) => s.replace('ProjectionBackdrop.allCases.map(\\.id)', '["default", "warm"]')), tests), /phone theme menu does not draw from/],
        ['corner mark on by default (live screen)', check(m(followF, (s) => s.replace('cornerMarkKey) private var showsCornerMark = false', 'cornerMarkKey) private var showsCornerMark = true')), tests), /not off by default/],
        ['corner mark on by default (settings)', check(m(settingsF, (s) => s.replace('showsCornerMark = false', 'showsCornerMark = true')), tests), /does not default to off/],
        ['canvas corner mark default on', check(m(canvasF, (s) => s.replace('showsCornerMark: Bool = false', 'showsCornerMark: Bool = true')), tests), /parameter does not default to off/],
        ['corner mark moved into the lyric area', check(m(canvasF, (s) => s.replace('.overlay(alignment: .topTrailing) { cornerMark }', '.overlay(alignment: .center) { cornerMark }')), tests), /not an overlay in the top corner/],
        ['dark picture on a light backdrop', check(m(brandF, (s) => s.replace('backdrop.isLight ? lightLogoURL : darkLogoURL', 'darkLogoURL')), tests), /dark picture off a light backdrop/],
        ['host not checked', check(m(brandF, (s) => s.replace('url.host == base.host', 'true')), tests), /own host/],
        ['brand skips the address rule', check(m(brandF, (s) => s.replace('ServiceOrgLogo.isAcceptable(path: path)', 'true')), tests), /isAcceptable/],
        ['an image loaded from elsewhere', check(m(followF, (s) => s + '\nlet v = AsyncImage(url: URL(string: "x"))\n'), tests), /other than the church brand/],
        ['.php addresses accepted', check(m(modelF, (s) => s.replace('!path.contains(".php")', 'true')), tests), /\.php/],
        ['other schemes accepted', check(m(modelF, (s) => s.replace('!path.contains("://")', 'true')), tests), /scheme/],
        ['SVG accepted', check(m(modelF, (s) => s.replace('type == "image/png"', 'type != nil')), tests), /image\/png/],
        ['address prefix dropped', check(m(modelF, (s) => s.replace('path.hasPrefix("/org-logo?")', 'true')), tests), /\/org-logo\? address/],
        ['brand kept after leaving', check(m(coordF, (s) => s.replace('songNotice = nil\n            churchBrand = nil\n            resetRunState()', 'songNotice = nil\n            resetRunState()')), tests), /when the TV leaves/],
        ['brand kept across a new join', check(m(coordF, (s) => s.replace('songNotice = nil\n        churchBrand = nil\n        resetRunState()', 'songNotice = nil\n        resetRunState()')), tests), /new join starts/],
        ['brand taken from somewhere else', check(m(coordF, (s) => s.replace('info.orgBranding', 'nil')), tests), /join reply/],
        ['brand set elsewhere', check(m(coordF, (s) => s + '\nextension TVServiceFollowCoordinator { func x() { churchBrand = nil } }\n'), tests), /somewhere other than/],
    ];
    for (const [name, found2, expect] of cases2) say(found2.some((p) => expect.test(p)), `mutation caught: ${name}`);
    say(check(m(canvasF, (s) => s + '\n// IHRGB(0.5, 0.5, 0.5) AsyncImage( churchBrand = nil\n'), tests).length === 0, 'a comment mentioning them is ignored');
    console.log(failures ? `\n${failures} failed` : '\nall passed');
    process.exit(failures ? 1 : 0);
}
