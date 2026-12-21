/**
 * iHymns - the settings Apple's upload check needs stay in the Xcode project (issue #2278)
 *
 * ELI5: App Store Connect refuses a build when certain small settings are missing. They are easy to lose in a
 * hand-edited project file and nothing else notices, so this reads the project and the plist files and fails
 * when one disappears.
 *
 * Detailed: audit docs/analysis/apple-testflight-readiness-2026-12-21.md, decisions D-013 / D-015. Every check
 * looks at the real file; a check that cannot fail is useless, so each one is proven by a "mutation" at the
 * bottom (the text is damaged in memory and the check must go red).
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const failures = [];
let n = 0;
const check = (name, ok) => { n++; if (!ok) failures.push(name); };

/** The build-settings blocks of the project that set a given PRODUCT_BUNDLE_IDENTIFIER. */
function blocks(pbx, bundleId) {
    return [...pbx.matchAll(/buildSettings = \{([\s\S]*?)\n\t\t\t\};/g)]
        .map((m) => m[1])
        .filter((b) => new RegExp(`PRODUCT_BUNDLE_IDENTIFIER = ${bundleId.replace(/\./g, '\\.')};`).test(b));
}

const checks = [
    /* 1. The watch app names its phone app. */
    ['watch names its companion', (pbx) => {
        const b = blocks(pbx, 'app.ihymns.watchkitapp');
        return b.length === 2 && b.every((x) => /INFOPLIST_KEY_WKCompanionAppBundleIdentifier = app\.ihymns;/.test(x));
    }],
];

const pbx = read('appApple/iHymns.xcodeproj/project.pbxproj');
for (const [name, fn] of checks) check(name, fn(pbx));

/* Mutation proof: damaging the text must turn each check red. */
const damage = { 'watch names its companion': (t) => t.replaceAll('INFOPLIST_KEY_WKCompanionAppBundleIdentifier', 'X') };
for (const [name, fn] of checks) {
    if (damage[name]) check(`mutation turns "${name}" red`, fn(damage[name](pbx)) === false);
}

if (failures.length) { console.error(`FAIL (${failures.length}/${n}):\n- ${failures.join('\n- ')}`); process.exit(1); }
console.log(`ok - ${n} checks`);
