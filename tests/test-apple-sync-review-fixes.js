/**
 * tests/test-apple-sync-review-fixes.js - source checks for the Apple accounts sync review fixes (#2300)
 *
 * ELI5
 * ----
 * Swift cannot be compiled in this check, so it reads the source as text. It makes sure that: the server only says
 * "the account's copy stays" when the other copy was really kept in Earlier versions; a rejected sign-in (HTTP 401)
 * ends the sign-in on this device; leaving an account only deletes what belongs to the account that is leaving;
 * what is waiting is checked again before the clear-out; a failed local clear-out is not ignored; one account has
 * one worker; and an unknown sign-in is looked up.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Every check runs over text handed to it, so the self-test at the bottom can damage the text (one change per check)
 * and prove the check turns red. Files are found from the tree; comments are removed first.
 *
 * Usage: node tests/test-apple-sync-review-fixes.js
 */
import { appSwiftFiles, read, stripSwift, braceBlock, selfTest } from './lib/swift-source.js';

selfTest();

const files = appSwiftFiles();
const find = (s) => files.find((f) => f.endsWith(s));
const swift = (s) => stripSwift(read(find(s)), { blankStrings: true });
const swiftKeep = (s) => stripSwift(read(find(s)));
const stripPhp = (src) => src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');

/** The body of `func name(` in `src` (first match), or ''. */
function body(src, name) {
    const m = new RegExp('func\\s+' + name + '\\s*\\(').exec(src);
    if (!m) return '';
    let depth = 1; let i = m.index + m[0].length;
    while (i < src.length && depth > 0) { if (src[i] === '(') depth++; else if (src[i] === ')') depth--; i++; }
    const open = src.indexOf('{', i);
    const b = open < 0 ? null : braceBlock(src, open);
    return b ? b.text : '';
}

const sources = () => ({
    api: stripPhp(read('appWeb/public_html/api.php')),
    saved: swift('AppRootViewModel+SavedItems.swift'),
    auth: swift('AppRootViewModel+Auth.swift'),
    deviceSignIn: swift('AppRootViewModel+DeviceSignIn.swift'),
    deletion: swift('AppRootViewModel+AccountDeletion.swift'),
    setlists: swift('AppRootViewModel+Setlists.swift'),
    leave: swiftKeep('OfflineStore+AccountLeave.swift'),
    items: swift('OfflineStore+SavedItems.swift'),
    rejected: swift('SessionController+Rejected.swift'),
    rejectedVm: swift('AppRootViewModel+Rejected.swift'),
    undo: swift('AppRootViewModel+SetlistUndo.swift'),
    worker: swift('AccountSyncWorker.swift'),
    signout: swift('AppRootViewModel+SignOutCheck.swift'),
    coordinator: swift('ProfileSyncCoordinator.swift'),
    engine: swift('ProfileSyncEngine.swift'),
    profileVm: swift('AppRootViewModel+ProfileSync.swift'),
    featuresAll: files.filter((f) => /IHFeatures\//.test(f) && !/\/Tests\//.test(f)).map((f) => stripSwift(read(f), { blankStrings: true })).join('\n'),
    outside: files.filter((f) => /\.swift$/.test(f) && !/\/Tests\//.test(f) && !/ProfileSync[A-Za-z]*\.swift$/.test(f)).map((f) => stripSwift(read(f), { blankStrings: true })).join('\n'),
    versions: stripPhp(read('appWeb/public_html/includes/setlist_versions.php')),
});

/** Each check returns [ok, detail]. */
const checks = {
    'the server says "account" only after the refused copy was stored': (s) => {
        const set = s.api.indexOf('$refusedCopyKept = setlistVersionsKeepRefused(');
        const use = s.api.indexOf("if ($refusedCopyKept) { $clashEntry['resolution'] = 'account'; }");
        const bare = (s.api.match(/\$clashEntry\['resolution'\] = 'account'/g) || []).length;
        return [set > 0 && use > set && bare === 1, 'order or count wrong'];
    },
    'two saved copies are the same only when words, plan and expiry all match': (s) => {
        const i = s.versions.indexOf('function setlistVersionsSave('); const b = s.versions.slice(i, s.versions.indexOf('setlistVersionsPrune($db', i));
        return [/\$newest\['SlotsJson'\]/.test(b) && /\$newest\['SetlistExpiresAt'\]/.test(b) && /=== \$slotsJson/.test(b) && /=== \$expiresAt/.test(b), b.slice(0, 300)];
    },
    'a 401 to the lookup of who is signed in ends the sign-in like any other 401': (s) => {
        const b = body(s.auth, 'refreshCurrentUser');
        return [/\.unauthorized/.test(b) && /endRejectedSignIn\(ifStill:/.test(b), b];
    },
    'a rejected sign-in clears the licensed content as a sign-out does, and the owner change ends the Undo offers': (s) => {
        const b = body(s.rejectedVm, 'endRejectedSignIn');
        const r = body(s.saved, 'refreshAccountState');
        return [/clearContentScopeAtSignOut\(\)/.test(b) && /refreshAccountState\(\)/.test(b) && /sessionNumber/.test(b) && /owner != monitor\.savedOwner \{ endSetlistUndoOffers\(\) \}/.test(r), b + r.slice(0, 200)];
    },
    'a tapped delete is saved for the person it was tapped under, checked after the refresh and before the store is touched': (s) => {
        const b = body(s.undo, 'saveSetlistDelete');
        const chk = b.indexOf('editOwner == owner');
        return [chk >= 0 && chk < b.indexOf('removeSetlistForUndo(') && /removeSetlistForUndo\(owner: owner/.test(b), b];
    },
    'a store that cannot be read agrees nothing at all, not even settings': (s) => {
        const b = body(s.signout, 'marksAgreedToDiscard');
        const c = b.indexOf('catch');
        return [c > 0 && /return keepEverything/.test(b.slice(c)) && /settings:\s*\[\]/.test(b) && !/deleteIds|keepAllSettings/.test(b), b];
    },
    'leaving never keeps its own list of waiting deletes: a delete is already a marked row': (s) => {
        const r = body(s.auth, 'resetLocalUserState');
        return [!/pendingSetlistDeletes|lateDeletes|unsavedDeletes|isCommitting/.test(r) && /endSetlistUndoOffers\(\)/.test(r) && !/expectingOwner|withoutHeldDeletes/.test(s.saved + s.setlists), r.slice(0, 300)];
    },
    'the engine only reads this device and loads the notebook: every write goes through landing, which checks the owner and the sign-in and never waits': (s) => {
        const land = body(s.coordinator, 'land');
        return [!/local\.write|stateStore\.save|setHolder/.test(s.engine) && /holder\(\) == \.held\(userId\)/.test(land) && /stillCurrent\(\)/.test(land) && !/\bawait\b/.test(land) && land.indexOf('holder()') < land.indexOf('local.write'), land.slice(0, 300)];
    },
    'the settings go to the signed-in person before the paused check, and only the settings sync files record who they belong to': (s) => {
        const b = body(s.profileVm, 'runProfileSettingsSync');
        return [b.indexOf('takeOver(userId:') > 0 && b.indexOf('takeOver(userId:') < b.indexOf('writesPausedNow') && !/setHolder/.test(s.outside), b.slice(0, 300)];
    },
    'what was agreed is never read as "everything": a failed read agrees nothing, and later settings changes are kept': (s) => {
        const b = body(s.signout, 'marksAgreedToDiscard');
        const r = body(s.auth, 'resetLocalUserState');
        return [/-> SignOutAgreement \{/.test(s.signout) && !/-> SignOutAgreement\? \{/.test(s.signout) && !/deleteIds|pendingSetlistDeletes/.test(b) && /unsentChanges\(/.test(b) && !/highestPendingNumber|settingsNumber/.test(b + r)
            && /discarding:\s*agreed\?\.settings/.test(r) && /discarding:\s*agreed\?\.marks/.test(r) && /discarding agreed/.test(s.coordinator), b + r.slice(0, 200)];
    },
    'the set-list worker reads the rows first, then just before each send checks the held list and that a removal still stands': (s) => {
        const b = body(s.worker, 'sendSetlists');
        const rows = b.indexOf('savedSetlistRows'); const held = b.indexOf('await held()'); const still = b.indexOf('isStillRemoved'); const send = b.indexOf('transport.removeSetlist');
        return [rows >= 0 && rows < held && held < still && still < send, b.slice(0, 300)];
    },
    'the person leaves the display settings by every route: the one place that sees nobody signed in, and the rejected sign-in, before the person is forgotten': (s) => {
        const refresh = body(s.saved, 'refreshAccountState');
        const ended = body(s.rejectedVm, 'endRejectedSignIn');
        const leaveAt = ended.indexOf('profileSync.leave(');
        return [/\.noAccount[\s\S]{0,160}hasFinishedSessionRestore[\s\S]{0,120}profileSync\.leave\(userId:\s*currentUser\?\.id\)/.test(refresh) && leaveAt > 0 && leaveAt < ended.indexOf('currentUser = nil'), refresh.slice(0, 200) + ended];
    },
    'the holder is one stored value, leaving notes the holder\'s own changes first and never waits, and forgetting leaves first': (s) => {
        const leave = body(s.coordinator, 'leave');
        const forget = body(s.coordinator, 'forget');
        const take = body(s.coordinator, 'takeOver');
        const noted = leave.indexOf('noteDeviceChanges'); const left = leave.indexOf('.left(');
        return [noted > 0 && left > noted && !/\bawait\b/.test(leave + take) && forget.indexOf('leave(userId:') > 0 && forget.indexOf('leave(userId:') < forget.indexOf('clear(') && /holder\(\) == \.held\(userId\)/.test(body(s.coordinator, 'land')) && !/claimed\s*=\s*true|cursor\s*=\s*0/.test(take) && !/isClaimable/.test(s.featuresAll), leave + forget];
    },
    'a 401 from the account ends the sign-in on this device': (s) => {
        const b = body(s.saved, 'syncAccount');
        return [/status == 401/.test(b) && /endRejectedSignIn\(ifStill:/.test(b), b.slice(0, 200)];
    },
    'the rejected sign-in is ended only if it is still the current one, with "signed out here" saved first': (s) => {
        const b = s.rejected;
        const guard = /current == token/.test(b);
        const order = b.indexOf('markSignedOutHere') > 0 && b.indexOf('markSignedOutHere') < b.indexOf('tokenStore.delete');
        return [guard && order, 'guard or order missing'];
    },
    'there is no wait between looking for a worker and making it': (s) => {
        const b = body(s.saved, 'syncAccount');
        const look = b.lastIndexOf('monitor.worker == nil', b.indexOf('AccountSyncWorker('));
        const make = b.indexOf('AccountSyncWorker(');
        const between = look >= 0 && make > look ? b.slice(look, make) : 'await';
        return [!/await/.test(between), between.slice(0, 200)];
    },
    'an unknown sign-in is looked up before the run is given up': (s) => {
        const b = body(s.saved, 'syncAccount');
        return [/\.connecting/.test(b) && /refreshCurrentUser\(\)/.test(b), b.slice(0, 300)];
    },
    'leaving only deletes the account that is really leaving; another open account is held': (s) => {
        const b = body(s.auth, 'resetLocalUserState');
        const c = body(s.auth, 'closeOnDevice');
        return [
            /monitor\.accountState/.test(b) && b.indexOf('accountState') < b.indexOf('monitor.accountState = .noAccount')
                && !/try\?\s+await offlineStore\.leaveAccount\(/.test(b)
                && /leaveAccountKeepingUnsent/.test(c) && /leaving \? \(discarding \?\? \[\]\) : \[\]/.test(c),
            (b + c).slice(0, 300),
        ];
    },
    'sign-out and sign-out everywhere fix what was agreed before the request and use it when clearing': (s) => {
        const ok = (src, name) => {
            const b = body(src, name);
            const agreed = b.indexOf('marksAgreedToDiscard');
            const request = b.search(/sessionController\.signOut(Everywhere)?\(\)/);
            return agreed > 0 && request > agreed && (b.match(/resetLocalUserState\(discarding: agreed\)/g) || []).length === 2;
        };
        return [ok(s.auth, 'signOut') && ok(s.deviceSignIn, 'signOutEverywhere'), 'order or use wrong'];
    },
    'a failed clear-out after account deletion is not ignored': (s) => {
        const all = s.auth + s.deletion;
        const forget = body(s.auth, 'forgetDeletedAccount');
        const closer = body(s.auth, 'closeRecordWithRetries');
        return [!/(?<!\()try\?\s+await offlineStore\.forgetAccount/.test(all) && /for attempt in 0\.\.</.test(forget) && /closeRecordWithRetries\(/.test(forget) && /for attempt in 0\.\.</.test(closer) && /closeAccount\(openId:/.test(closer) && /IHLog\.auth\.error/.test(forget), forget.slice(0, 200)];
    },
    'the clear-out of leaving never swallows an error without closing the record': (s) => {
        const c = body(s.auth, 'closeOnDevice');
        return [/catch/.test(c) && /closeRecordWithRetries\(openId:/.test(c) && /IHLog\.auth\.error/.test(c), c.slice(0, 200)];
    },
    'two stored lists are the same only when their extras match too': (s) => {
        const b = body(s.items, 'sameListContent');
        return [/relocatedExtras\(first\.extras\)\s*==\s*relocatedExtras\(second\.extras\)/.test(b), b];
    },
    'a move is checked against the list as it is now': (s) => {
        const b = body(s.setlists, 'movedSongs');
        const m = body(s.setlists, 'moveSongs');
        return [/< songs\.count/.test(b) && /min\(max\(toOffset/.test(b) && /movedSongs\(/.test(m) && !/\.move\(fromOffsets/.test(m), b + m];
    },
    'items of an account with a record (open or held) are never counted for someone else': (s) => {
        const b = body(s.leave, 'unsentCountOfUnheldAccounts');
        return [/FROM account_on_device"/.test(b) && !/closedAt IS NOT NULL/.test(b), b.slice(0, 200)];
    },
};

let failures = 0;
const base = sources();
for (const [name, fn] of Object.entries(checks)) {
    const [ok, detail] = fn(base);
    if (ok) console.log('  PASS  ' + name); else { failures++; console.log('  FAIL  ' + name + '\n        ' + String(detail).slice(0, 500)); }
}

// Self-test: one change per check; each must turn its own check red.
const damage = {
    'the server says "account" only after the refused copy was stored': (s) => ({ ...s, api: s.api.replace('if ($refusedCopyKept) { $clashEntry', 'if (true) { $clashEntry') }),
    'the set-list worker reads the rows first, then just before each send checks the held list and that a removal still stands': (s) => ({ ...s, worker: s.worker.replace('try await !store.isStillRemoved', 'false && try await !store.isStillRemoved').replace('await held().contains(id)', 'false') }),
    'the person leaves the display settings by every route: the one place that sees nobody signed in, and the rejected sign-in, before the person is forgotten': (s) => ({ ...s, rejectedVm: s.rejectedVm.replace('profileSync.leave(userId: currentUser?.id)', '') }),
    'the holder is one stored value, leaving notes the holder\'s own changes first and never waits, and forgetting leaves first': (s) => ({ ...s, coordinator: s.coordinator.replace('stateStore.setHolder(.left(holder))', 'stateStore.setHolder(.held(holder)); stateStore.setHolder(.left(holder))').replace('state.noteDeviceChanges(schema: schema, bindings: ProfileSettingBindings.all, local: local)\n                stateStore.save(state, userId: holder)', 'stateStore.save(state, userId: holder)') }),
    'a 401 from the account ends the sign-in on this device': (s) => ({ ...s, saved: s.saved.replace('endRejectedSignIn(ifStill:', 'noteIt(ifStill:') }),
    'the rejected sign-in is ended only if it is still the current one, with "signed out here" saved first': (s) => ({ ...s, rejected: s.rejected.replace('current == token', 'true') }),
    'there is no wait between looking for a worker and making it': (s) => ({ ...s, saved: s.saved.replace('if monitor.worker == nil || monitor.workerOpenId != account.openId {\n                monitor.worker = Account', 'let again = await apiClient.currentSignIn()\n                monitor.worker = Account') }),
    'an unknown sign-in is looked up before the run is given up': (s) => ({ ...s, saved: s.saved.replace('refreshCurrentUser()', 'refreshCurrent()') }),
    'leaving only deletes the account that is really leaving; another open account is held': (s) => ({ ...s, auth: s.auth.replace('leaving ? (discarding ?? []) : []', '(discarding ?? [])') }),
    'sign-out and sign-out everywhere fix what was agreed before the request and use it when clearing': (s) => ({ ...s, auth: s.auth.replace('resetLocalUserState(discarding: agreed)', 'resetLocalUserState()') }),
    'two saved copies are the same only when words, plan and expiry all match': (s) => ({ ...s, versions: s.versions.replace("$newest['SlotsJson']", "$newest['Name']").replace("$newest['SlotsJson']", "$newest['Name']") }),
    'a 401 to the lookup of who is signed in ends the sign-in like any other 401': (s) => ({ ...s, auth: s.auth.replace('.unauthorized', '.offline') }),
    'a rejected sign-in clears the licensed content as a sign-out does, and the owner change ends the Undo offers': (s) => ({ ...s, saved: s.saved.replace('endSetlistUndoOffers()', 'noteIt()') }),
    'a tapped delete is saved for the person it was tapped under, checked after the refresh and before the store is touched': (s) => ({ ...s, undo: s.undo.replace('editOwner == owner', 'true') }),
    'what was agreed is never read as "everything": a failed read agrees nothing, and later settings changes are kept': (s) => ({ ...s, auth: s.auth.replace('discarding: agreed?.settings', 'discarding: nil') }),
    'a store that cannot be read agrees nothing at all, not even settings': (s) => ({ ...s, signout: s.signout.replace('return keepEverything', 'return SignOutAgreement(marks: [], settings: [])') }),
    'leaving never keeps its own list of waiting deletes: a delete is already a marked row': (s) => ({ ...s, auth: s.auth.replace('endSetlistUndoOffers()', 'pendingSetlistDeletes = []') }),
    'the engine only reads this device and loads the notebook: every write goes through landing, which checks the owner and the sign-in and never waits': (s) => ({ ...s, coordinator: s.coordinator.replace('stateStore.holder() == .held(userId), ', '') }),
    'the settings go to the signed-in person before the paused check, and only the settings sync files record who they belong to': (s) => ({ ...s, profileVm: s.profileVm.replace('        profileSync.takeOver(userId: userId)\n', '').replace('let session = syncMonitor.sessionNumber', 'profileSync.takeOver(userId: userId); let session = syncMonitor.sessionNumber') }),
    'a failed clear-out after account deletion is not ignored': (s) => ({ ...s, deletion: s.deletion + '\n try? await offlineStore.forgetAccount(accountId: 1)' }),
    'the clear-out of leaving never swallows an error without closing the record': (s) => ({ ...s, auth: s.auth.replace(/closeRecordWithRetries\(openId:/g, 'closeIt(openId:') }),
    'two stored lists are the same only when their extras match too': (s) => ({ ...s, items: s.items.replace('relocatedExtras(first.extras) == relocatedExtras(second.extras)', 'true') }),
    'a move is checked against the list as it is now': (s) => ({ ...s, setlists: s.setlists.replace('< songs.count', '< 1000') }),
    'items of an account with a record (open or held) are never counted for someone else': (s) => ({ ...s, leave: s.leave.replace('FROM account_on_device"', 'FROM account_on_device WHERE closedAt IS NOT NULL"') }),
};
for (const [name, fn] of Object.entries(checks)) {
    const hurt = damage[name](base);
    const changed = JSON.stringify(hurt) !== JSON.stringify(base);
    const [ok] = fn(hurt);
    if (changed && !ok) console.log('  PASS  self-test: ' + name);
    else { failures++; console.log('  FAIL  self-test did not turn red (' + (changed ? 'check still passed' : 'damage did not apply') + '): ' + name); }
}

if (failures) { console.log('\n' + failures + ' failure(s)'); process.exit(1); }
console.log('\nAll checks passed');
