/**
 * iHymns — an Apple app declares background audio when it plays audio, in a way that reaches the built app.
 *
 * ELI5: without one particular line in each app's Info.plist, a hymn stops playing when the screen locks.
 *
 * WHY (#2220): the project asked for it through `INFOPLIST_KEY_UIBackgroundModes` / `…WKBackgroundModes` build
 * settings, which Xcode silently ignores, so no built app had it. Apple's key is `UIBackgroundModes` = `audio`
 * on iOS, tvOS, visionOS and watchOS
 * (https://developer.apple.com/documentation/xcode/configuring-background-execution-modes).
 *
 * THE WATCH is different: today it is only a remote control and plays nothing, and Apple's review rule 2.5.4
 * forbids declaring a background mode an app does not use. So a watchOS app must declare it exactly when its own
 * screens (`Apps/<name>` or `IHFeatures/WatchRelay`) use a player, and not otherwise.
 *
 * The app targets are read from the project, never from a typed list.
 */
import fs from 'node:fs';
import { stripHtmlComments } from './lib/strip-source.js';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const APPLE = path.join(ROOT, 'appApple');

const blocks = (text) => new Map([...text.matchAll(/^\t\t([0-9A-F]{24})(?: \/\*[^\n]*?\*\/)? = \{\n([\s\S]*?)^\t\t\};$/gm)].map((m) => [m[1], m[2]]));
const declaresAudio = (plist) => /<key>UIBackgroundModes<\/key>\s*<array>(?:\s*<string>[^<]*<\/string>)*?\s*<string>audio<\/string>/.test(stripHtmlComments(plist));

function judge(pbx, readPlist, watchPlays) {
    const all = blocks(pbx);
    const problems = [];
    let apps = 0;
    for (const body of all.values()) {
        if (!/isa = PBXNativeTarget;/.test(body) || !/productType = "com\.apple\.product-type\.application[^"]*";/.test(body)) continue;
        apps++;
        const name = /\bname = "?([^";]+)"?;/.exec(body)[1];
        const listId = /buildConfigurationList = ([0-9A-F]{24})/.exec(body)[1];
        const configs = [...all.get(listId).matchAll(/^\t\t\t\t([0-9A-F]{24})/gm)].map((m) => all.get(m[1]));
        if (configs.length === 0) problems.push(`${name}: no build configurations found`);
        for (const c of configs) {
            if (/SDKROOT = watchos;/.test(c)) {
                const own = /\bINFOPLIST_FILE = "?([^";]+)"?;/.exec(c)?.[1];
                const declared = own ? declaresAudio(readPlist(own)) : false;
                if (declared !== watchPlays) problems.push(`${name}: the Watch ${watchPlays ? 'plays audio but does not declare' : 'plays no audio but declares'} background audio`);
                continue;
            }
            const file = /\bINFOPLIST_FILE = "?([^";]+)"?;/.exec(c)?.[1];
            if (!file) problems.push(`${name}: a configuration has no Info.plist file`);
            else if (!declaresAudio(readPlist(file))) problems.push(`${name}: ${file} does not declare UIBackgroundModes audio`);
        }
    }
    const expected = (pbx.match(/productType = "com\.apple\.product-type\.application[^"]*";/g) ?? []).length;
    if (apps === 0 || apps !== expected) problems.push(`judged ${apps} app targets but the project has ${expected}`);
    if (/^\s*INFOPLIST_KEY_(UI|WK)BackgroundModes/m.test(pbx + '\n' + xcconfigs)) problems.push('a background-modes build setting is back; Xcode ignores it, use the Info.plist file');
    return problems;
}

let failed = 0;
const check = (ok, label) => { console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };

const pbx = fs.readFileSync(path.join(APPLE, 'iHymns.xcodeproj/project.pbxproj'), 'utf8');
const read = (f) => fs.readFileSync(path.join(APPLE, f), 'utf8');
const files = (dir) => execFileSync('git', ['ls-files', dir], { cwd: ROOT, encoding: 'utf8' }).split('\n').filter(Boolean);
const xcconfigs = files('appApple/*.xcconfig').map((f) => fs.readFileSync(path.join(ROOT, f), 'utf8')).join('\n');
const watchSources = [...files('appApple/Packages/iHymnsKit/Sources/IHFeatures/WatchRelay'), ...files('appApple/Apps/iHymnsWatch')]
    .filter((f) => f.endsWith('.swift'));
const watchPlays = watchSources.some((f) => /\b(AVPlayer|AVQueuePlayer|AVPlayerItem|VideoPlayer|AVAudioPlayer|AVAudioSession|AVAudioEngine|AVFoundationAudioPlaybackEngine|SongAudioPlaybackEngine|SongAudioPlayerViewModel|NowPlayingViewModel|SongMediaSection|NowPlayingBar)\b/
    .test(fs.readFileSync(path.join(ROOT, f), 'utf8').replace(/\/\/.*$/gm, '')));
check(watchSources.length > 1, `read the Watch screens (${watchSources.length} files)`);
const problems = judge(pbx, read, watchPlays);
check(problems.length === 0, 'each app declares background audio exactly as it uses it');
[...new Set(problems)].forEach((p) => console.log(`        ${p}`));
check(judge(pbx, (f) => read(f).replace('<string>audio</string>', ''), watchPlays).length > 0, 'self-test: a missing audio entry is caught');
check(judge(pbx + '\nINFOPLIST_KEY_WKBackgroundModes = audio;', read, watchPlays).length > 0, 'self-test: the ignored build setting is caught');
check(judge(pbx.replace(/\t+INFOPLIST_FILE = Apps\/iHymnsTV\/Info\.plist;\n/, ''), read, watchPlays).length > 0, 'self-test: a configuration without its file is caught');
check(judge(pbx, read, !watchPlays).length > 0, 'self-test: a Watch declaration that does not match its use is caught');
/* The direction App Review cares about: a Watch that plays nothing but declares audio. */
const declaring = pbx.replace(/SDKROOT = watchos;/g, 'SDKROOT = watchos;\n\t\t\t\tINFOPLIST_FILE = Apps/iHymnsTV/Info.plist;');
check(declaring !== pbx && judge(declaring, read, false).some((p) => p.includes('plays no audio but declares')),
    'self-test: a silent Watch that declares background audio is caught');

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
