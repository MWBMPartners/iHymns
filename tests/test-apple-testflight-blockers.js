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
    /* 2. The iPad lists all four orientations; the iPhone lists three. */
    ['main app lists screen orientations', (pbx) => {
        const b = blocks(pbx, 'app.ihymns').filter((x) => /SDKROOT = auto;/.test(x));
        const four = ['Portrait', 'PortraitUpsideDown', 'LandscapeLeft', 'LandscapeRight'];
        return b.length === 2 && b.every((x) => {
            const ipad = /UISupportedInterfaceOrientations_iPad = "([^"]*)"/.exec(x)?.[1] ?? '';
            const phone = /UISupportedInterfaceOrientations_iPhone = "([^"]*)"/.exec(x)?.[1] ?? '';
            return four.every((o) => ipad.includes(`UIInterfaceOrientation${o}`)) && phone.includes('Portrait') && phone.includes('LandscapeLeft');
        });
    }],
    /* 3. The Mac has its own sandboxed permission list, no push key, a category, and the hardened runtime. */
    ['mac sandbox, category and hardened runtime', (pbx) => {
        const b = blocks(pbx, 'app.ihymns').filter((x) => /SDKROOT = auto;/.test(x));
        const ent = fs.existsSync(path.join(ROOT, 'appApple/Apps/iHymns/Generated/iHymns-macOS.entitlements'))
            ? read('appApple/Apps/iHymns/Generated/iHymns-macOS.entitlements') : '';
        const on = (k) => new RegExp(`<key>${k}</key>\\s*<true/>`).test(ent);
        return b.length === 2 && b.every((x) =>
            /"CODE_SIGN_ENTITLEMENTS\[sdk=macosx\*\]" = "?Apps\/iHymns\/Generated\/iHymns-macOS(-Debug)?\.entitlements"?;/.test(x)
            && /"INFOPLIST_KEY_LSApplicationCategoryType\[sdk=macosx\*\]" = "public\.app-category\.music";/.test(x)
            && /"ENABLE_HARDENED_RUNTIME\[sdk=macosx\*\]" = YES;/.test(x))
            && on('com.apple.security.app-sandbox') && on('com.apple.security.network.client')
            && !/aps-environment/.test(ent.replace(/<!--[\s\S]*?-->/g, ''));
    }],
];

/* 4. Privacy manifests: the main app and the TV app declare the data the code sends and UserDefaults. */
const stripC = (s) => s.replace(/<!--[\s\S]*?-->/g, '');
const manifestOk = (xml) => {
    const m = stripC(xml);
    return ['EmailAddress', 'OtherUserContent', 'ProductInteraction', 'DeviceID'].every((k) => m.includes(`<string>NSPrivacyCollectedDataType${k}</string>`))
        && m.includes('NSPrivacyAccessedAPICategoryUserDefaults') && m.includes('CA92.1') && !/PhaseZeroSkeleton/.test(m);
};
const mainManifest = read('appApple/Apps/iHymns/Sources/PrivacyInfo.xcprivacy');
const tvManifest = read('appApple/Apps/iHymnsTV/Sources/PrivacyInfo.xcprivacy');
check('main privacy manifest declares what is sent', manifestOk(mainManifest));
check('tv privacy manifest declares what is sent', manifestOk(tvManifest) && !/renders ONLY/.test(tvManifest));
check('mutation: manifest without email is red', manifestOk(tvManifest.replace('EmailAddress', 'X')) === false);
check('mutation: manifest without UserDefaults is red', manifestOk(mainManifest.replaceAll('NSPrivacyAccessedAPICategoryUserDefaults', 'X')) === false);

/* 5. No placeholder widget in the gallery. */
const widgetSrc = read('appApple/Apps/iHymnsWidgets/Sources/IHymnsWidgetsBundle.swift').replace(/\/\/[^\n]*/g, '');
const noPlaceholder = (src) => !/PhaseZero|skeleton widget/i.test(src);
check('widget bundle has no placeholder widget', noPlaceholder(widgetSrc));
check('mutation: a placeholder widget is caught', noPlaceholder(widgetSrc + '\nPhaseZeroWidget()') === false);

/* 6. The server follows the release channel (D-015). */
const channelOk = (xcconfig, plistMain, plistTv, swift) =>
    /^IH_API_CHANNEL = main$/m.test(xcconfig)
    && [plistMain, plistTv].every((p) => /<key>IHAPIChannel<\/key>\s*<string>\$\(IH_API_CHANNEL\)<\/string>/.test(p))
    && /case "alpha": \.dev/.test(swift) && /case "beta": \.beta/.test(swift) && /case "rc"[^:]*: \.rc/.test(swift)
    && /default: \.prod/.test(swift) && /rc\.ihymns\.app/.test(swift);
const chan = ['appApple/Config/Shared.xcconfig', 'appApple/Apps/iHymns/Generated/Info.plist', 'appApple/Apps/iHymnsTV/Info.plist', 'appApple/Packages/iHymnsKit/Sources/IHAPI/APIEnvironment.swift'].map(read);
check('server follows the release channel', channelOk(...chan));
check('mutation: unknown channel no longer falling back to live is red', channelOk(chan[0], chan[1], chan[2], chan[3].replace('default: .prod', 'default: .dev')) === false);
check('mutation: missing plist key is red', channelOk(chan[0], chan[1].replace('IHAPIChannel', 'X'), chan[2], chan[3]) === false);

/* 7. The GitHub upload workflows stay switched off (D-013). Only a manual run may start them. */
const triggers = (yml) => {
    const m = /^on:\n((?:[ \t]+.*\n|\n)*)/m.exec(yml.replace(/^[ \t]*#.*\n/gm, ''));
    return m ? [...m[1].matchAll(/^  ([a-z_]+):/gm)].map((k) => k[1]) : null;
};
const offOk = (yml) => { const t = triggers(yml); return t !== null && t.length === 1 && t[0] === 'workflow_dispatch' && /DO NOT USE - see D-013/.test(yml); };
const deployYml = read('.github/workflows/apple-deploy.yml');
const dmgYml = read('.github/workflows/apple-dmg.yml');
check('apple-deploy.yml is manual only and marked do-not-use', offOk(deployYml));
check('apple-dmg.yml is manual only and marked do-not-use', offOk(dmgYml));
check('mutation: a push trigger is caught', offOk(deployYml.replace('on:\n', 'on:\n  push:\n    branches: [alpha]\n')) === false);

const pbx = read('appApple/iHymns.xcodeproj/project.pbxproj');
for (const [name, fn] of checks) check(name, fn(pbx));

/* Mutation proof: damaging the text must turn each check red. */
const damage = {
    'mac sandbox, category and hardened runtime': (t) => t.replaceAll('public.app-category.music', 'public.app-category.games'),
    'main app lists screen orientations': (t) => t.replaceAll('UISupportedInterfaceOrientations_iPad', 'X'), 'watch names its companion': (t) => t.replaceAll('INFOPLIST_KEY_WKCompanionAppBundleIdentifier', 'X') };
for (const [name, fn] of checks) {
    if (damage[name]) check(`mutation turns "${name}" red`, fn(damage[name](pbx)) === false);
}

if (failures.length) { console.error(`FAIL (${failures.length}/${n}):\n- ${failures.join('\n- ')}`); process.exit(1); }
console.log(`ok - ${n} checks`);
