/**
 * tests/test-apple-keychain-isolation.js
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5
 * ----
 * The Swift tests once created a certificate and a private key in the developer's own Keychain every time
 * they ran, and the clean-up did not work, so they piled up without limit. This guard fails the build if
 * anything that allowed that comes back.
 *
 * Detailed (rule #34)
 * -------------------
 * Every .swift, script and workflow file is found by walking the tree. Comments are removed from Swift
 * first. Rules:
 *   1. `SecItem*` functions are called in one file only, the one declaring `SystemSecItemClient`, and each
 *      of its four operations returns early when `KeychainHostGuard.isRefused`.
 *   2. No app or test code uses the calls that write keys or certificates to a Keychain behind the client's
 *      back, lists identities, or changes trust settings.
 *   3. `kSecClassCertificate` appears only in the identity store's repair read, which never adds one.
 *   4. Tests never construct the real client (except the test that proves it refuses), never build a
 *      Keychain-backed store without `client:`, and never call `AuthStorage.live()`.
 *   5. A `delete` on the client is never thrown away.
 *   6. The host guard reads no environment variable beyond the markers for tests and previews.
 *   7. Nothing runs a bare `swift test`: only the isolated runner does, and it keeps its probe, its
 *      sandbox and no unsandboxed fallback.
 *   8. Self-tests: each rule is run on a deliberately broken copy of the real tree and must report it.
 *
 * Usage: node tests/test-apple-keychain-isolation.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { REPO, swiftFiles, read, stripSwift, callArguments, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 900) : ''));
}

/** Scripts and workflows that could start the tests. */
function runnerFiles() {
    const out = [];
    const walk = (dir) => {
        if (!fs.existsSync(path.join(REPO, dir))) return;
        for (const e of fs.readdirSync(path.join(REPO, dir), { withFileTypes: true })) {
            const rel = dir + '/' + e.name;
            if (e.isDirectory()) { if (!['.build', 'build', 'node_modules'].includes(e.name)) walk(rel); }
            else if (/\.(sh|ya?ml|rb)$/.test(e.name) || e.name === 'Fastfile' || dir.startsWith('tools/githooks')) out.push(rel);
        }
    };
    ['appApple/Scripts', 'appApple/fastlane', 'tools', '.github', 'scripts'].forEach(walk);
    return out;
}

const swift = new Map(swiftFiles().map((f) => [f, stripSwift(read(f))]));
const scripts = new Map(runnerFiles().map((f) => [f, read(f)]));

const isTest = (f) => /(^|\/)(Tests|UITests)\//.test(f);
const name = (f) => f.split('/').pop();

function judge(swiftMap, scriptMap) {
    const p = [];

    // 1: one doorway
    const callers = [...swiftMap].filter(([, c]) => /\bSecItem(Add|CopyMatching|Update|Delete)\b/.test(c)).map(([f]) => f);
    const doorway = [...swiftMap].find(([, c]) => /\bstruct\s+SystemSecItemClient\b/.test(c));
    if (!doorway) p.push('rule1: SystemSecItemClient not found');
    else {
        for (const f of callers) if (f !== doorway[0]) p.push('rule1: ' + name(f) + ' calls SecItem* directly');
        const guards = (doorway[1].match(/guard\s*!\s*KeychainHostGuard\.isRefused\s+else\s*\{\s*return/g) || []).length;
        if (guards !== 4) p.push('rule1: all four operations must return early in a test host (found ' + guards + ')');
        if (/errSecItemNotFound/.test(doorway[1])) p.push('rule1: a refusal must never answer "not found" (callers then create an item)');
    }

    // 2: nothing goes round it
    const banned = /\b(kSecAttrIsPermanent|SecKeyGeneratePair|SecPKCS12Import|SecItemImport|SecKeychainItemImport|SecIdentitySetPreferred|SecCertificateSetPreferred|SecKeychain[A-Z]\w*|SecIdentityCreateWithCertificate|kSecClassIdentity|SecTrustSettings\w*|SecCertificateAddToKeychain)\b/;
    for (const [f, c] of swiftMap) {
        const m = banned.exec(c);
        if (m) p.push('rule2: ' + name(f) + ' uses ' + m[1]);
    }

    // 3: certificate items
    for (const [f, c] of swiftMap) {
        if (isTest(f) || !c.includes('kSecClassCertificate')) continue;
        if (name(f) !== 'LANRemoteIdentityStore.swift') p.push('rule3: ' + name(f) + ' mentions kSecClassCertificate');
        else if ((c.match(/kSecClassCertificate/g) || []).length !== 1 || !/func storedCertificateItems[\s\S]*?kSecClassCertificate[\s\S]*?copyMatching/.test(c)) {
            p.push('rule3: the store may only READ certificate items, in storedCertificateItems()');
        }
    }

    // 4: tests cannot fall back to the real Keychain
    for (const [f, c] of swiftMap) {
        if (!isTest(f)) continue;
        if (/\bSystemSecItemClient\b/.test(c) && name(f) !== 'KeychainHostGuardTests.swift') p.push('rule4: ' + name(f) + ' constructs the real client');
        for (const type of ['KeychainTokenStore', 'KeychainPairedTVStore', 'KeychainLANRemotePairingAuthority', 'LANRemoteIdentityStore']) {
            for (const call of callArguments(c, type)) {
                if (!/\bclient\s*:/.test(call.args)) p.push('rule4: ' + name(f) + ' builds ' + type + ' without client:');
            }
        }
        if (/AuthStorage\s*\.\s*live\s*\(/.test(c)) p.push('rule4: ' + name(f) + ' calls AuthStorage.live()');
    }

    // A UI test launches a separate app. Each launch must deny access there too.
    for (const [f, c] of swiftMap) {
        if (!f.includes('UITests/')) continue;
        for (const launch of c.matchAll(/(\w+)\.launch\s*\(/g)) {
            if (!c.slice(0, launch.index).trimEnd().endsWith(launch[1] + '.launchEnvironment["IHYMNS_DENY_KEYCHAIN"] = "1"')) {
                p.push('rule4: ' + name(f) + ' launches an app without Keychain denial');
            }
        }
    }

    // 5: delete results are used
    for (const [f, c] of swiftMap) {
        if (/^\s*(_\s*=\s*)?client\.delete\(/m.test(c)) p.push('rule5: ' + name(f) + ' throws away a delete result');
    }

    // 6: no off switch
    const guard = [...swiftMap].find(([, c]) => /\benum\s+KeychainHostGuard\b/.test(c));
    if (!guard) p.push('rule6: KeychainHostGuard not found');
    else {
        const read6 = [...guard[1].matchAll(/environment\s*\[\s*"([^"]+)"\s*\]/g)].map((m) => m[1]).sort();
        if (read6.join(',') !== 'IHYMNS_DENY_KEYCHAIN,XCODE_RUNNING_FOR_PREVIEWS,XCTestBundlePath,XCTestConfigurationFilePath,XCTestSessionIdentifier') p.push('rule6: the guard reads ' + read6.join(', '));
        if (/getenv\s*\(/.test(guard[1])) p.push('rule6: the guard must not call getenv');
    }

    // 7: only the isolated runner runs the tests
    const RUNNER = 'appApple/Scripts/swift-test-isolated.sh';
    for (const [f, c] of scriptMap) {
        const code = c.split('\n').filter((l) => !/^\s*(#|printf|echo)/.test(l)).join('\n');
        // a help line inside a quoted heredoc is text, not a command
        const commands = code.replace(/<<'EOF'\n[\s\S]*?\nEOF\n/g, '');
        const joined = commands.replace(/\\\r?\n/g, ' ');
        const unsafe = /(?:^|[\s;&|("'\/])(?:swift\s+test\b|swiftpm-testing-helper\b|xctest\b|xcodebuild\s+(?:[^\n]*?\s)?test(?:-without-building)?\b|run_tests\s*\()/m;
        if (f !== RUNNER && unsafe.test(joined)) {
            p.push('rule7: ' + f + ' runs tests outside the isolated runner');
        }
    }
    const ui = [...swiftMap.keys()].some(f => f.endsWith('UITests/DuoUITestCase.swift'));
    if (!ui) p.push('rule4: UI launch sources missing');
    const runner = scriptMap.get(RUNNER);
    if (runner && (!runner.includes('swift build --build-tests --disable-keychain') ||
        runner.includes('--disable-sandbox') || !runner.includes('export IHYMNS_DENY_KEYCHAIN=1'))) p.push('rule7: build or child protection missing');
    if (!runner) p.push('rule7: the isolated runner is missing');
    else {
        const lines = runner.split('\n').filter(l => l.includes('"$HELPER"') && !l.includes('-x "$HELPER"'));
        if (lines.length !== 1 || !lines[0].trimStart().startsWith('sandbox-exec -f "$PROFILE" /usr/bin/env ') ||
            /^\s*[^#\n]*\bswift test\b/m.test(runner)) p.push('rule7: only the isolated Swift Testing helper may run tests');
        if (!/sandbox-exec -f "\$PROFILE" "\$\{WORK\}\/probe" \|\| stop/.test(runner)) p.push('rule7: the runner must stop when the probe fails');
    }
    if (![...scriptMap].some(([f, c]) => f === '.github/workflows/apple.yml' && c.includes('run: bash appApple/Scripts/swift-test-isolated.sh'))) {
        p.push('rule7: Apple CI must use the isolated runner');
    }
    if (runner && (!runner.includes("grep -Eq 'Test run with [1-9][0-9]* test'") ||
        !runner.includes("grep -E 'Test .* passed after'") ||
        runner.indexOf('"${WORK}/probe" || stop') > runner.indexOf('--test-bundle-path'))) {
        p.push('rule7: probe and positive test evidence required');
    }
    const ci = scriptMap.get('.github/workflows/apple.yml') ?? '';
    if (!ci.includes('--recovery-core') || !ci.includes('IHYMNS_LAN_LOOPBACK_TESTS:') ||
        !ci.includes('fourWrongCodesTearDownConnection')) p.push('rule7: recovery or TLS coverage missing from Apple CI');
    const sb = read('appApple/Scripts/no-keychain.sb').replace(/^\s*;.*$/gm, '');
    if (!sb.includes('(deny mach-lookup') || !sb.includes('(deny file-read* file-write*')) {
        p.push('rule7: service and filesystem denial are both required');
    }
    for (const needed of ['com.apple.SecurityServer', 'securityd', 'trustd', 'Library/Keychains']) {
        if (!sb.includes(needed)) p.push('rule7: the sandbox profile no longer denies ' + needed);
    }
    return p;
}

console.log('Read ' + swift.size + ' Swift files and ' + scripts.size + ' scripts/workflows.');
check('found Swift files and scripts to judge', swift.size > 50 && scripts.size > 5);
const problems = judge(swift, scripts);
check('every isolation rule holds on the real source', problems.length === 0, problems.join('\n        '));

/* ---- self-tests ---- */
function broken(rule, map, suffix, fn) {
    const copy = new Map(map);
    const key = [...copy.keys()].find((k) => k.endsWith(suffix));
    if (!key) throw new Error('self-test target missing: ' + suffix);
    const after = fn(copy.get(key));
    if (after === copy.get(key)) throw new Error('self-test changed nothing: ' + suffix + ' / ' + rule);
    copy.set(key, after);
    const found = map === swift ? judge(copy, scripts) : judge(swift, copy);
    check('self-test: ' + rule, found.some((m) => m.startsWith(rule.split(' ')[0])), found.join('; ') || 'nothing reported');
}
broken('rule1: function alias', swift, 'KeychainPairedTVStore.swift', c => c + '\nlet save = Security.SecItemAdd\n');
broken('rule4: UI app launch', swift, 'UITests/DuoUITestCase.swift', c => c + '\napp.launch()\n');
broken('rule1: a direct SecItemAdd is caught', swift, 'KeychainPairedTVStore.swift', (c) => c + '\nfunc x() { SecItemAdd(q, nil) }\n');
broken('rule1: a removed host check is caught', swift, 'IHKeychain/SecItemClient.swift', (c) => c.replace('guard !KeychainHostGuard.isRefused else { return errSecNotAvailable }', ''));
broken('rule2: a permanent key is caught', swift, 'LANRemoteIdentity.swift', (c) => c + '\nlet a = kSecAttrIsPermanent\n');
broken('rule3: adding a certificate item is caught', swift, 'KeychainLANRemotePairingAuthority.swift', (c) => c + '\nlet a = kSecClassCertificate\n');
broken('rule4: the real client in a test is caught', swift, 'LANRemoteIdentityStoreTests.swift', (c) => c + '\nlet a = SystemSecItemClient()\n');
broken('rule4: a store without client: in a test is caught', swift, 'KeychainPairingAuthorityTests.swift', (c) => c + '\nlet a = KeychainPairedTVStore(service: "x")\n');
broken('rule5: a discarded delete is caught', swift, 'LANRemoteIdentityStore.swift', (c) => c + '\n    client.delete(query)\n');
broken('rule6: an override variable is caught', swift, 'KeychainHostGuard.swift', (c) => c + '\nlet a = facts.environment["ALLOW_REAL_KEYCHAIN"]\n');
broken('rule7: skipped rejection suite', scripts, 'workflows/apple.yml', c => c.replace('IHYMNS_LAN_LOOPBACK_TESTS:', 'IGNORED:'));
broken('rule7: direct test helper', scripts, 'Scripts/check.sh', c => c + '\n/usr/bin/swiftpm-testing-helper --test-bundle-path path\n');
broken('rule7: Xcode test without building', scripts, 'Scripts/check.sh', c => c + '\nxcodebuild test-without-building\n');
broken('rule7: no positive test evidence', scripts, 'swift-test-isolated.sh', c => c.replace("grep -E 'Test .* passed after'", 'true'));
broken('rule7: a bare swift test is caught', scripts, 'Scripts/check.sh', (c) => c + '\nswift test\n');
broken('rule7: a bare swift test in the Fastfile is caught', scripts, 'fastlane/Fastfile', (c) => c + '\n  sh("cd x && swift test")\n');
broken('rule7: an unsandboxed runner is caught', scripts, 'swift-test-isolated.sh', (c) => c.replace('sandbox-exec -f "$PROFILE" /usr/bin/env', 'swift test'));
broken('rule7: a runner that ignores the probe is caught', scripts, 'swift-test-isolated.sh', (c) => c.replace('"${WORK}/probe" || stop', '"${WORK}/probe" || true ||'));

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
