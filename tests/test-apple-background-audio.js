/**
 * iHymns — every Apple app declares background audio in a way that reaches the built app.
 *
 * ELI5: without one particular line in each app's Info.plist, a hymn stops playing when the screen locks.
 *
 * WHY (#2220): the project asked for it through `INFOPLIST_KEY_UIBackgroundModes` / `…WKBackgroundModes` build
 * settings, which Xcode silently ignores, so no built app had it. Apple's key is `UIBackgroundModes` = `audio`
 * on iOS, tvOS, visionOS and watchOS
 * (https://developer.apple.com/documentation/xcode/configuring-background-execution-modes).
 *
 * The app targets are read from the project, never from a typed list.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const APPLE = path.join(ROOT, 'appApple');

const blocks = (text) => new Map([...text.matchAll(/^\t\t([0-9A-F]{24})(?: \/\*[^\n]*?\*\/)? = \{\n([\s\S]*?)^\t\t\};$/gm)].map((m) => [m[1], m[2]]));
const declaresAudio = (plist) => /<key>UIBackgroundModes<\/key>\s*<array>(?:\s*<string>[^<]*<\/string>)*?\s*<string>audio<\/string>/.test(plist.replace(/<!--[\s\S]*?-->/g, ''));

function judge(pbx, readPlist) {
    const all = blocks(pbx);
    const problems = [];
    let apps = 0;
    for (const body of all.values()) {
        if (!/isa = PBXNativeTarget;/.test(body) || !/productType = "com\.apple\.product-type\.application";/.test(body)) continue;
        apps++;
        const name = /\bname = "?([^";]+)"?;/.exec(body)[1];
        const listId = /buildConfigurationList = ([0-9A-F]{24})/.exec(body)[1];
        const configs = [...all.get(listId).matchAll(/^\t\t\t\t([0-9A-F]{24})/gm)].map((m) => all.get(m[1]));
        if (configs.length === 0) problems.push(`${name}: no build configurations found`);
        for (const c of configs) {
            const file = /\bINFOPLIST_FILE = "?([^";]+)"?;/.exec(c)?.[1];
            if (!file) problems.push(`${name}: a configuration has no Info.plist file`);
            else if (!declaresAudio(readPlist(file))) problems.push(`${name}: ${file} does not declare UIBackgroundModes audio`);
        }
    }
    if (apps === 0) problems.push('no app targets found');
    if (/INFOPLIST_KEY_(UI|WK)BackgroundModes/.test(pbx)) problems.push('a background-modes build setting is back; Xcode ignores it, use the Info.plist file');
    return problems;
}

let failed = 0;
const check = (ok, label) => { console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };

const pbx = fs.readFileSync(path.join(APPLE, 'iHymns.xcodeproj/project.pbxproj'), 'utf8');
const read = (f) => fs.readFileSync(path.join(APPLE, f), 'utf8');
const problems = judge(pbx, read);
check(problems.length === 0, 'every app target declares background audio in its Info.plist');
[...new Set(problems)].forEach((p) => console.log(`        ${p}`));
check(judge(pbx, (f) => read(f).replace('<string>audio</string>', '')).length > 0, 'self-test: a missing audio entry is caught');
check(judge(pbx + '\nINFOPLIST_KEY_WKBackgroundModes = audio;', read).length > 0, 'self-test: the ignored build setting is caught');
check(judge(pbx.replace(/\t+INFOPLIST_FILE = Apps\/iHymnsTV\/Info\.plist;\n/, ''), read).length > 0, 'self-test: a configuration without its file is caught');

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
