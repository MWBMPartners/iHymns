/**
 * tests/test-apple-account-api-contract.js - the Apple app's account calls match what the server really has
 * (accounts programme #2300, phase A1; rules #34, #35, #56)
 *
 * ELI5
 * ----
 * The app asks the server for things by name (`devices_list`, `avatar_upload`...) and reacts to the server's
 * short "reason" words (`wrong_password`...). If the app names an action the server does not have, or reacts to
 * a word the server never says, nothing crashes: the feature just quietly never works. This check compares the
 * Swift source with `api.php` and `api-docs.yaml` and fails on any mismatch.
 *
 * Detailed
 * --------
 *  1. Every `action: "x"` written in `AccountEndpoints.swift` is a `case 'x'` in `api.php` AND a path in
 *     `api-docs.yaml` (the list comes from the Swift file, not from here).
 *  2. Every raw value of `AccountReason` is a word the server actually sends: it appears as a quoted word in
 *     `api.php` or `api-docs.yaml` (comments removed from the Swift side; the server side is searched as text).
 *  3. Every endpoint built in `AccountEndpoints.swift` sets `capturesAuthReasons: true`, so a 401, 429 or 503
 *     arrives with its word (otherwise `wrong_password` would be read as "signed out").
 *  4. The Swift decoders never match the server's sentence: no file in the account code compares `message`
 *     to a typed sentence (words only come from `AccountReason`).
 *  5. Self-test: the word and action finders can fail (a made-up action and a made-up word are reported).
 *
 * Mutation proof (each turned the guard red, then was restored): renaming one action in the Swift file;
 * changing one reason word's spelling; dropping `capturesAuthReasons: true` from one endpoint.
 *
 * Usage: node tests/test-apple-account-api-contract.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { REPO, KIT_SOURCES, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 900) : ''));
}

const rel = (p) => path.relative(REPO, p);
const endpointsFile = rel(path.join(KIT_SOURCES, 'IHAPI', 'AccountEndpoints.swift'));
const reasonFile = rel(path.join(KIT_SOURCES, 'IHAPI', 'AccountReason.swift'));
const apiPhp = fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', 'api.php'), 'utf8');
const apiYaml = fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', 'api-docs.yaml'), 'utf8');

/** Every `action: "x"` in already-stripped Swift (string contents kept). */
export const actionsIn = (code) => [...code.matchAll(/\baction:\s*"([a-z_]+)"/g)].map((m) => m[1]);
/** Every `case name = "word"` raw value in the reason enum. */
export const wordsIn = (code) => [...code.matchAll(/\bcase\s+[A-Za-z0-9_]+\s*=\s*"([a-z_]+)"/g)].map((m) => m[1]);

const serverHasAction = (a) => new RegExp("case\\s+'" + a + "'\\s*:").test(apiPhp) && apiYaml.includes('/api.php?action=' + a + ':');
const serverSaysWord = (w) => new RegExp("['\"`: ]" + w + "['\"` ,)]").test(apiPhp) || new RegExp('[`\'" ]' + w + '[`\'" ,.:)]').test(apiYaml);

// Self-test (rule #34): the finders must be able to say "no".
check('self-test: a made-up action is reported', serverHasAction('definitely_not_an_action') === false);
check('self-test: a made-up reason word is reported', serverSaysWord('definitely_not_a_reason') === false);
check('self-test: a real action and a real word are found', serverHasAction('devices_list') && serverSaysWord('wrong_password'));

const endpointsCode = stripSwift(read(endpointsFile), { blankStrings: false });
const reasonCode = stripSwift(read(reasonFile), { blankStrings: false });

const actions = [...new Set(actionsIn(endpointsCode))];
check('AccountEndpoints.swift names at least 20 actions (the scan is finding them)', actions.length >= 20, actions.length);
const missingActions = actions.filter((a) => !serverHasAction(a));
check('every action the app names exists in api.php and api-docs.yaml', missingActions.length === 0, missingActions.join(', '));

const words = wordsIn(reasonCode);
check('AccountReason has at least 30 words (the scan is finding them)', words.length >= 30, words.length);
const unknownWords = words.filter((w) => !serverSaysWord(w));
check('every reason word the app knows is a word the server sends', unknownWords.length === 0, unknownWords.join(', '));

// 3. every Endpoint(...) built there captures auth reasons.
const builtCount = (endpointsCode.match(/\bEndpoint\(\s*action:/g) || []).length;
const withFlag = (endpointsCode.match(/capturesAuthReasons:\s*true/g) || []).length;
check('at least 20 endpoints are built', builtCount >= 20, builtCount);
check('every endpoint built there sets capturesAuthReasons: true', withFlag >= builtCount, builtCount + ' built, ' + withFlag + ' with the flag');

// 4. nobody compares a server sentence.
const accountSwift = [
    'IHAPI/AccountReason.swift', 'IHAPI/AccountEndpoints.swift', 'IHAPI/APIClient+Account.swift', 'IHAPI/AccountDecoding.swift'
].map((f) => stripSwift(read(rel(path.join(KIT_SOURCES, f))), { blankStrings: true }));
check('no account code compares the error message to a typed sentence',
    accountSwift.every((c) => !/\bmessage\s*==\s*"/.test(c) && !/\.message\.(contains|hasPrefix)\(/.test(c)));

console.log(failures === 0 ? '\nAll checks passed.' : '\n' + failures + ' check(s) failed.');
process.exit(failures === 0 ? 0 : 1);
