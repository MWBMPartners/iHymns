/**
 * tests/test-apple-sign-out-guard.js - the Apple app asks before a sign-out loses unsent changes
 * (account rewrite PR 3b, step I5, epic #2180)
 *
 * ELI5
 * ----
 * Signing out clears the favourites, set lists and settings kept on the device. If some change never reached the
 * account, that clearing would lose it for good. So (always, whatever the site's switches say) the app first
 * tries to send everything waiting, counts what is still unsent, and refuses to clear until the person has been
 * asked. Three things quietly break this: a screen that signs out without going through the check; a new queue
 * of unsent changes that nobody remembered to count; and a sign-out that clears a store the check never looked at.
 * This guard reads the Swift source and turns each into a red build.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Files are found from the tree and comments removed. Nothing is a typed list of queues: the list of "unsent
 * change" stores is DERIVED from the offline store (every `func saved<Name>Rows(`, whose rows carry the unsent mark), and
 * what a sign-out clears is `leaveAccount(`. Checks:
 *   1. every saved-item store the offline store has (`saved<Name>Rows(` in IHPersistence) has its marked rows counted in
 *      `countUnsentChanges()`, which `prepareSignOut()` calls;
 *   2. `prepareSignOut()` returns `.none` only when signed out (decision D-061, B1: it always asks, so it must NOT be tied to
 *      the site's `appStatus?.profileSync` switch) and
 *      signed in, flushes each queue it counts, and syncs the shared settings, all before it counts;
 *   3. the view model's `signOut(` and `signOutEverywhere(` both call `ensureNothingUnsent(` BEFORE the session
 *      controller, and `ensureNothingUnsent` skips only for an explicit `discardUnsent` flag;
 *   4. no screen calls the session controller's sign-out directly: only the view model does;
 *      A queue that cannot be READ is "unknown", never "zero": no queue count may use `try?` (which turns a
 *      failure into 0), `prepareSignOut()` must record `couldNotCount`, and `ensureNothingUnsent` must ask
 *      whenever `needsAsking` (something waiting OR unknown), not only when the total is above zero.
 *   5. `resetLocalUserState` leaves the open account (`leaveAccount(`), which removes that account's saved items,
 *      and the shared-settings notebook is forgotten there;
 *   1b. every table in the migration that has a `changeId` (the unsent mark) has its own reader in that list;
 *   6. self-tests: an uncounted queue, a missing early return, a check placed after the sign-out, and a screen
 *      that bypasses the view model are each reported.
 *
 * (Review fix: an unreadable offline store used to count as 0, so a sign-out could wipe unsent changes it never
 * counted. The count-with-`try?`, the missing `couldNotCount` and the total-only check are now each caught.)
 *
 * Mutations tried when this was written (each turned it red, then was restored): removing the setlist count
 * from `prepareSignOut`; moving `ensureNothingUnsent` after the controller call in `signOut`; removing the
 * `isSignedInNow` early return; calling `sessionController.signOut()` from a view.
 *
 * Usage: node tests/test-apple-sign-out-guard.js
 */
import { appSwiftFiles, read, stripSwift, callArguments, braceBlock, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 700) : ''));
}

const files = appSwiftFiles();
const find = (s) => files.find((f) => f.endsWith(s));
const code = new Map(files.map((f) => [f, stripSwift(read(f), { blankStrings: true })]));

/** The body of `func name(` in `src` (first match), or null. */
function funcBody(src, name) {
    const m = new RegExp('func\\s+' + name + '\\s*\\(').exec(src);
    if (!m) return null;
    let depth = 1; let i = m.index + m[0].length;
    while (i < src.length && depth > 0) { if (src[i] === '(') depth++; else if (src[i] === ')') depth--; i++; }
    const open = src.indexOf('{', i);
    if (open < 0) return null;
    const b = braceBlock(src, open);
    return b ? b.text : null;
}

/** Judge the sources. PURE. */
function judge(src) {
    const problems = [];
    // 1. queues derived from the store
    const queues = [...new Set([...src.store.matchAll(/func\s+(saved[A-Za-z]*Rows)\s*\(/g)].map((m) => m[1]))];
    if (queues.length < 2) problems.push('expected at least 2 saved...Rows readers in the offline store, found ' + queues.length);
    // Every table that carries the unsent mark (a `changeId` column) has a reader that the count uses.
    const marked = [];
    for (const m of (src.migration || '').matchAll(/create\(table:\s*"([a-z_]+)"\)\s*\{[\s\S]*?\n        \}/g)) {
        if (/column\("changeId"/.test(m[0])) marked.push(m[1]);
    }
    if (marked.length < 2) problems.push('found only ' + marked.length + ' tables with an unsent mark in the migration; the finder is broken');
    for (const table of marked) {
        const reader = 'saved' + table.replace(/^saved_/, '').replace(/(^|_)([a-z])/g, (_, __, c) => c.toUpperCase()) + 'Rows';
        if (!queues.includes(reader)) problems.push('the table ' + table + ' carries the unsent mark but has no ' + reader + ' reader that the count uses');
    }
    const prepare = funcBody(src.check, 'prepareSignOut');
    if (prepare === null) return problems.concat('prepareSignOut() not found');
    // The counting lives in ONE function, `countUnsentChanges()`, that the sync status line uses too (#2300 A6, rule #35);
    // prepareSignOut() must call it (after flushing), and it must count every queue.
    const counter = funcBody(src.vmAll, 'countUnsentChanges');
    if (counter === null) return problems.concat('countUnsentChanges() not found');
    for (const q of queues) {
        if (!new RegExp('\\b' + q + '\\s*\\([^)]*\\)\\s*\\.filter\\(\\\\\\.isMarked\\)').test(counter)) problems.push('countUnsentChanges() does not count the marked rows of "' + q + '"');
    }
    const callAt = prepare.search(/\bcountUnsentChanges\s*\(/);
    if (callAt < 0) problems.push('prepareSignOut() must count through countUnsentChanges(), the one counting function');
    // 2. early return, flush before count
    const earlyAt = prepare.search(/guard\s+await\s+isSignedInNow\(\)\s+else\s*\{\s*return\s*\.none\s*\}/);
    if (earlyAt < 0) problems.push('prepareSignOut() must return .none only when not signed in (guard await isSignedInNow() else { return .none })');
    if (/profileSync\s*==\s*true/.test(prepare.replace(/syncProfileSettings/g, ''))) problems.push('prepareSignOut() must not depend on the site\'s profileSync switch: sign-out always asks (D-061, B1)');
    const flushes = [...prepare.matchAll(/\b(syncAccount|syncProfileSettings|runProfileSettingsSync)\s*\(/g)];
    // The settings engine may be busy with an earlier run: sign-out waits for it to be idle (then runs again) before it counts.
    const idleAt = prepare.search(/\bprofileSync\.waitUntilIdle\s*\(/);
    if (idleAt < 0 || (callAt >= 0 && idleAt > callAt)) problems.push('prepareSignOut() must wait for the settings engine to be idle before it counts');
    if (!/==\s*\.busy/.test(prepare)) problems.push('prepareSignOut() must run the settings sync again while it reports busy');
    if (flushes.length < 2) problems.push('prepareSignOut() must send what is waiting (syncAccount) and sync the shared settings (found ' + flushes.length + ' flush/sync calls)');
    if (callAt >= 0 && flushes.some((m) => m.index > callAt)) problems.push('prepareSignOut() flushes after it has started counting');
    // 2b. a queue that cannot be read is unknown, never zero
    for (const q of queues) {
        if (new RegExp('try\\?\\s*await\\s+offlineStore\\.' + q + '\\b').test(counter)) problems.push('countUnsentChanges() counts "' + q + '" with try?, which turns an unreadable queue into 0');
    }
    // One per queue for the open account, plus one for the "connecting" case (account number not known yet).
    if ([...counter.matchAll(/\bcouldNotCount\s*=\s*true\b/g)].length < queues.length + 1) problems.push('countUnsentChanges() must set couldNotCount for EVERY queue that cannot be read, and for the connecting case');
    if (!/\.connecting\s*:/.test(counter) || !/offlineStore\.unsentCountOfUnheldAccounts\s*\(/.test(counter)) problems.push('countUnsentChanges() must count the unsent items of accounts not held when the account number is not known (connecting)');
    // 3. the view model's sign-outs go through the check, before the controller
    for (const [name, controllerCall] of [['signOut', 'sessionController.signOut'], ['signOutEverywhere', 'sessionController.signOutEverywhere']]) {
        const body = funcBody(src.vmAll, name);
        if (body === null) { problems.push('the view model has no ' + name + '()'); continue; }
        const checkAt = body.search(/ensureNothingUnsent\s*\(/);
        const ctlAt = body.search(new RegExp(controllerCall.replace('.', '\\.') + '\\s*\\('));
        if (checkAt < 0 || ctlAt < 0 || checkAt > ctlAt) problems.push(name + '() must call ensureNothingUnsent( before ' + controllerCall + '(');
    }
    const ensure = funcBody(src.check, 'ensureNothingUnsent');
    if (ensure === null || !/unsent\.needsAsking/.test(ensure)) problems.push('ensureNothingUnsent must ask whenever unsent.needsAsking (waiting or unknown), not only when total > 0');
    if (!/var\s+needsAsking\s*:\s*Bool\s*\{\s*total\s*>\s*0\s*\|\|\s*couldNotCount\s*\}/.test(src.check)) problems.push('UnsentChanges.needsAsking must be `total > 0 || couldNotCount`');
    if (ensure === null || !/guard\s+!discardUnsent\s+else\s*\{\s*return\s*\}/.test(ensure)) problems.push('ensureNothingUnsent must skip the check only for an explicit discardUnsent');
    // 4. no screen signs out directly
    for (const [f, c] of src.all) {
        if (f.includes('AppRootViewModel') || f.includes('/IHAuth/')) continue;
        if (/sessionController\s*\.\s*(signOut|signOutEverywhere)\s*\(/.test(c)) problems.push(f.split('/').pop() + ' signs out through the session controller, bypassing the unsent-changes check');
    }
    // 5. what the reset clears is what the check counts
    const reset = funcBody(src.authVm, 'resetLocalUserState');
    if (reset === null) problems.push('resetLocalUserState() not found');
    else {
        const closer = funcBody(src.authVm, 'closeOnDevice') || '';
        if (!/closeOnDevice\s*\(/.test(reset) || !/offlineStore\.leaveAccount\s*\(/.test(closer)) problems.push('resetLocalUserState() must leave the open account (closeOnDevice, which calls offlineStore.leaveAccount), which removes its saved items');
        if (!/offlineStore\.clearItemsWithoutRecord\s*\(/.test(reset)) problems.push('resetLocalUserState() must also clear items of an account with no record (offlineStore.clearItemsWithoutRecord), which the connecting count includes');
        if (!/profileSync\.forget\s*\(/.test(reset)) problems.push('resetLocalUserState() must forget the shared-settings notebook (profileSync.forget)');
    }
    return problems;
}

const checkFile = find('IHFeatures/AppRootViewModel+SignOutCheck.swift');
const storeFiles = files.filter((f) => /IHPersistence\/OfflineStore[^/]*\.swift$/.test(f));
const authFile = find('IHFeatures/AppRootViewModel+Auth.swift');
const vmFiles = files.filter((f) => /IHFeatures\/AppRootViewModel[^/]*\.swift$/.test(f));
check('found the sign-out check, the offline store, and the auth view model files', !!checkFile && storeFiles.length >= 2 && !!authFile);

const sources = {
    check: code.get(checkFile),
    store: storeFiles.map((f) => code.get(f)).join('\n'),
    vmAll: vmFiles.map((f) => code.get(f)).join('\n'),
    authVm: code.get(authFile),
    migration: files.filter((f) => /OfflineStore\+SavedItemsMigration\.swift$/.test(f)).map((f) => stripSwift(read(f), { blankStrings: false })).join('\n'),
    all: code,
};
const real = judge(sources);
check('the sign-out check holds on the real source', real.length === 0, real.join('\n        '));

/* ---- self-tests ---- */
const mut = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };
const with_ = (key, fn) => ({ ...sources, [key]: fn(sources[key]) });
check('self-test: an uncounted store is caught', judge(with_('vmAll', (c) => mut(c, /do \{ lists = try await offlineStore\.savedSetlistRows\(owner: account\.owner\)\.filter\(\\\.isMarked\)\.count \} catch \{ couldNotCount = true \}/, 'lists = 0'))).length > 0);
check('self-test: counting rows that are not only the marked ones is caught', judge(with_('vmAll', (c) => mut(c, /savedFavoriteRows\(owner: account\.owner\)\.filter\(\\\.isMarked\)\.count/, 'savedFavoriteRows(owner: account.owner).count'))).length > 0);
check('self-test: counting a store with try? (unreadable = 0) is caught', judge(with_('vmAll', (c) => mut(c, /do \{ favourites = try await offlineStore\.savedFavoriteRows\(owner: account\.owner\)\.filter\(\\\.isMarked\)\.count \} catch \{ couldNotCount = true \}/, 'favourites = (try? await offlineStore.savedFavoriteRows(owner: account.owner).filter(\\.isMarked).count) ?? 0'))).length > 0);
check('self-test: an unreadable store that does not set couldNotCount is caught', judge(with_('vmAll', (c) => mut(c, /catch \{ couldNotCount = true \}/, 'catch { }'))).length > 0);
check('self-test: asking only when the total is above zero is caught', judge(with_('check', (c) => mut(c, /if unsent\.needsAsking \{/, 'if unsent.total > 0 {'))).length > 0);
check('self-test: no wait for the settings engine is caught', judge(with_('check', (c) => mut(c, /await profileSync\.waitUntilIdle\(\)/, 'await noteIt()'))).length > 0);
check('self-test: a missing early return is caught', judge(with_('check', (c) => mut(c, /guard await isSignedInNow\(\) else \{ return \.none \}\n/, '\n'))).length > 0);
check('self-test: tying the question to the site switch is caught', judge(with_('check', (c) => mut(c, /guard await isSignedInNow\(\) else/, 'guard appStatus?.profileSync == true, await isSignedInNow() else'))).length > 0);
check('self-test: a check placed after the controller call is caught', judge(with_('vmAll', (c) =>
    mut(mut(c, /try await ensureNothingUnsent\(discardUnsent: discardUnsent\)([\s\S]*?)do \{(\s*)try await sessionController\.signOut\(\)/, 'do {$2try await sessionController.signOut()'),
        /\n        await resetLocalUserState\(discarding: agreed\)\n    \}/, '\n        try await ensureNothingUnsent(discardUnsent: discardUnsent)\n        await resetLocalUserState(discarding: agreed)\n    }'))).length > 0);
check('self-test: a screen that signs out through the controller is caught', (() => {
    const all = new Map(code); all.set('IHFeatures/SomeView.swift', 'func tapped() async { try? await viewModel.sessionController.signOut() }');
    return judge({ ...sources, all }).length > 0;
})());
check('self-test: a reset that does not leave the account is caught', judge(with_('authVm', (c) => mut(c, /offlineStore\.leaveAccount\(/, 'offlineStore.somethingElse('))).length > 0);
check('self-test: a discard that skips the check by default is caught', judge(with_('check', (c) => mut(c, /guard !discardUnsent else \{ return \}/, 'guard false else { return }'))).length > 0);
check('self-test: a new saved store nobody counts is caught', judge(with_('store', (s) => s + '\npublic func savedTagRows(owner: Int) async throws -> [Int] { [] }\n')).length > 0);
check('self-test: a new table with an unsent mark and no reader is caught', judge(with_('migration', (m) => m + '\n        try database.create(table: "saved_tag") { table in\n            table.column("changeId", .text)\n        }\n')).length > 0);

check('self-test: dropping the connecting count is caught', judge(with_('vmAll', (c) => mut(c, /offlineStore\.unsentCountOfUnheldAccounts\(\)/, 'offlineStore.savedFavoriteRows(owner: .device).count'))).length > 0);
check('self-test: a reset that leaves items with no record is caught', judge({ ...sources, authVm: mut(sources.authVm, /offlineStore\.clearItemsWithoutRecord\(\)/, 'offlineStore.expireHeldItems()') }).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
