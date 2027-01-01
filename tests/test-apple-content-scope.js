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
t('app_status carries the sign-in when there is one (the answer depends on who asks)', /appStatus = Endpoint\(action: "app_status", optionalAuth: true\)/.test(strip('IHAPI/AppStatusEndpoint.swift')));
const vm = strip('IHFeatures/AppRootViewModel+ContentScope.swift');
for (const [what, re] of [
    ['saved songs are emptied', /removeAllSavedSongs\(\)/], ['downloaded files are emptied', /removeAllCachedMedia\(\)/],
    ['the cached song list is emptied', /removeAllSongSummaries\(\)/], ['recently viewed is emptied', /recentlyViewedStore\.clear\(\)/],
    ['a first answer of public-domain empties too', /empties = decision == \.clear \|\| \(decision == \.remember && scope == \.publicDomain\)/],
    ['the Spotlight index is emptied', /spotlightIndexer\.removeAll\(\)/], ['the song list is fetched again after a change', /if empties \{\s*(?:\/\/[^\n]*\s*)?await loadCatalogue\(\)/],
]) t(what, re.test(vm));
// #2602 (D-257): the launch answer is a signed-out one, so it is not acted on until the saved sign-in has been looked at.
t('the status read acts on the answer only after the saved sign-in is back', /if hasFinishedSessionRestore \{\s*await applyContentScope\(status\?\.contentScope\)/.test(strip('IHFeatures/AppRootViewModel+Captcha.swift')));
t('launch settles the answer after the saved sign-in, before any sync', /restoreFromStorage\([\s\S]*?await settleLaunchContentScope\(signedOut: restoreWorked && !signedIn\)[\s\S]*?await syncAfterSignIn\(/.test(strip('IHFeatures/AppRootViewModel+Auth.swift')));
t('the settling rule applies the answer only when signed out', /if signedOut \{\s*await applyContentScope\(appStatus\?\.contentScope\)\s*\} else \{\s*appStatus = appStatus\?\.withoutContentScope\(\)/.test(vm));
// The sign-in sync moved to AppRootViewModel+MergeAsk.swift in #2300 A6; it still refreshes the user, then the answer.
const auth = strip('IHFeatures/AppRootViewModel+Auth.swift');
const signInSync = strip('IHFeatures/AppRootViewModel+MergeAsk.swift');
t('after sign-in the answer is asked for again', /await refreshCurrentUser\((?:resolvingUnknownOwner: false)?\)\s*(?:\/\/[^\n]*\s*)*(?:takeOverDeviceSettingsIfPersonChanged\(\)\s*(?:\/\/[^\n]*\s*)*)?await refreshContentScope\(\)/.test(signInSync));
t('sign-out (and account deletion) empty a licensed reader\'s saved songs', /closeOnDevice\(open[\s\S]{0,900}?await refreshAccountState\(\)\s*(?:\/\/[^\n]*\s*)*await clearContentScopeAtSignOut\(\)/.test(auth));
// D-176: the server leaves the word out after a failed read. A reader of that answer must not take it as "rule off"
// and show titles: every use of the live status value is a change-only one, or falls back to the remembered word.
const liveReads = execSync('git ls-files "' + kit + '**/*.swift"', { cwd: root }).toString().split('\n').filter(Boolean)
    .flatMap((f) => read(f).replace(/\/\/.*$/gm, '').split('\n').filter((l) => /appStatus\?\.contentScope/.test(l)));
t('found the reads of the live status word (floor 2)', liveReads.length >= 2);
// `== .licensed` is safe too: a missing word there only means no extra reason to empty (sign-out, D-252).
// Handing it straight to `applyContentScope` is safe: that does nothing with a missing word (checked below).
t('each falls back to the remembered word, only watches for a change, or only adds an emptying', liveReads.every((l) =>
    /\|\| appStatus\?\.contentScope == \.licensed$/.test(l.trim()) ||
    l.trim() === 'await applyContentScope(appStatus?.contentScope)' ||
    /appStatus\?\.contentScope \?\? ContentScopeMemory\(\)\.load\(\)/.test(l) || /\.onChange\(of: rootViewModel\.appStatus\?\.contentScope\)/.test(l)));
t('a missing word changes nothing', /guard let next else \{ return \.none \}/.test(scope));

console.log(failed === 0 ? '\nAll assertions passed.' : `\n${failed} FAILED`);
process.exit(failed === 0 ? 0 : 1);
