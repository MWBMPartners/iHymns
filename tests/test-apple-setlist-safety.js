/**
 * tests/test-apple-setlist-safety.js - the Apple set-list safety net: Duplicate, Undo, Recently deleted and
 * Earlier versions keep their promises (accounts phase A5, #2300; rules #35, #54, #56, #60, #62; D-036)
 *
 * ELI5
 * ----
 * These four features exist so a set list is never lost by accident. The easy mistakes are: a duplicate that
 * quietly copies the share link or the helpers who can edit the list; "Use this version" swapping an old copy in
 * before the current one is safely saved; a delete that happens before the ten seconds are up; a "Delete for
 * good" with no question; an app newer than the server showing screens the server cannot serve; or a sync that
 * stops saying how old each edit is. This guard reads the Swift source and checks all of that, then breaks
 * copies of the source to prove each check can fail.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Nothing is typed as a file list: files come from the tree (non-test app code), comments are stripped first.
 *   1. Duplicate: `Setlist.duplicate` builds a NEW id (`Setlist.makeId()`), empty `extras`, no times, never
 *      reads `extras`, never names a share link, helpers, schedule or expiry; the view model uses it and saves
 *      through `persistAndSync`.
 *   2. Restore saves the current state first: in `useSetlistVersion` the push (`pushCurrentSetlistsToServer`)
 *      comes before `setlistVersionRestore(`, its failure throws, and nothing else in the app calls
 *      `setlistVersionRestore(`.
 *   3. Undo: the delete from the set lists screen goes through `requestDeleteSetlist` (not the immediate
 *      `deleteSetlist`, except the tvOS branch, which keeps today's behaviour); the real delete runs only from
 *      the timer or sign-out; the window equals the website's `UNDO_WINDOW_MS`; the timer never cancels itself;
 *      sign-out commits waiting deletes before it counts.
 *   4. Sync: the one `syncSetlists(` call passes `ages:`; `AgedSetlist` writes `ageSeconds`, never negative,
 *      and the server reads `ageSeconds`.
 *   5. No destructive step without a question: "Delete for good" and "Use this version" are reached only from an
 *      `.alert(` confirmation; every Button has a title or label, and the row buttons name the set list.
 *   6. Server flags: Recently deleted / Earlier versions are offered only under `offersSetlistHistory`, which
 *      rests on `offersAccountScreens`; the screens take `available: false` as "nothing here".
 *   7. Words come from `AccountRefusal` and `SetlistSafetyMessages`, never a server sentence; the reason words
 *      are known to the app and used by the server; the key phrases agree with the website.
 *   8. The new screens are gated to iOS, macOS and visionOS, never open the website or touch the Keychain.
 *   9. Self-tests: every rule is run on a broken copy and must report a problem.
 *
 * Usage: node tests/test-apple-setlist-safety.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { appSwiftFiles, read, stripSwift, callArguments, braceBlock, REPO, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 900) : ''));
}

const web = (p) => fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', p), 'utf8');
const kit = (rel) => path.join('appApple/Packages/iHymnsKit/Sources', rel);
const files = appSwiftFiles();
const strip = (rel, blank = false) => stripSwift(read(rel), { blankStrings: blank });
const mutate = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };
const find = (name) => { const f = files.find((x) => x.endsWith('/' + name)); if (!f) throw new Error('missing ' + name); return f; };
/** The body of `func name(`...`{ ... }` in code, or ''. */
function funcBody(code, name) {
    const at = code.search(new RegExp('func\\s+' + name + '\\s*[<(]'));
    if (at < 0) return '';
    const open = code.indexOf('{', code.indexOf(')', at));
    const blk = open < 0 ? null : braceBlock(code, open);
    return blk ? blk.text : '';
}

const safetyModel = strip(find('SetlistSafety.swift'), false);
const vmSafety = strip(find('AppRootViewModel+SetlistSafety.swift'), false);
const vmUndo = strip(find('AppRootViewModel+SetlistUndo.swift'), false);
const vmSetlists = strip(find('AppRootViewModel+Setlists.swift'), false) + '\n' + strip(find('AppRootViewModel+SetlistSend.swift'), false);
const vmPrimary = strip(find('AppRootViewModel.swift'), false);
const vmSignOut = strip(find('AppRootViewModel+SignOutCheck.swift'), false);
const vmAuth = strip(find('AppRootViewModel+Auth.swift'), false);
const listView = strip(find('SetlistsView.swift'), false);
const detailView = strip(find('SetlistDetailView.swift'), false);
const deletedView = strip(find('RecentlyDeletedSetlistsView.swift'), false);
const versionsView = strip(find('SetlistVersionsView.swift'), false);
const undoBar = strip(find('SetlistUndoBar.swift'), false);
const supportView = strip(find('SetlistKeptCopySupport.swift'), false);
const messages = strip(find('SetlistSafetyMessages.swift'), false);
const endpoints = stripSwift(fs.readFileSync(path.join(REPO, kit('IHAPI/SetlistsEndpoints.swift')), 'utf8'), { blankStrings: false });

/* ---------- 1: duplicate ---------- */
function judgeDuplicate(model, vm) {
    const problems = [];
    const body = funcBody(model, 'duplicate');
    if (!body) return ['Setlist.duplicate is missing'];
    if (!/id:\s*Setlist\.makeId\(\)/.test(body)) problems.push('the copy does not get a new id from Setlist.makeId()');
    if (!/extras:\s*\[:\]/.test(body)) problems.push('the copy does not start with empty extras (that is where share link, helpers, schedule and expiry live)');
    if (!/createdAt:\s*nil/.test(body) || !/updatedAt:\s*nil/.test(body)) problems.push('the copy keeps the old times');
    if (/\bself\.extras\b|(?<![\w.])extras\s*[:,)]\s*(?!\[:\])\w|\bextras\b\s*(?=[}\n])/.test(body.replace(/extras:\s*\[:\]/, ''))) problems.push('the copy reads the original\'s extras');
    if (/shareId|collaborat|schedule|expiresAt|\bplan\b/i.test(body)) problems.push('the copy names a share link, helpers, schedule, expiry or plan');
    if (!/songs:\s*songs/.test(body)) problems.push('the copy does not carry the songs');
    const d = funcBody(vm, 'duplicateSetlist');
    if (!/\.duplicate\(existingNames:/.test(d)) problems.push('duplicateSetlist does not use Setlist.duplicate');
    if (!/persistAndSync\(touchedSetlistId:\s*copy\.id,\s*operation:\s*\.upsert\)/.test(d)) problems.push('the copy is not saved through the one outbox (persistAndSync)');
    if (/Setlist\(/.test(d)) problems.push('duplicateSetlist builds a set list itself');
    return problems;
}
check('Duplicate copies a name and songs only, with a new id, through the one outbox', judgeDuplicate(safetyModel, vmSafety).length === 0, judgeDuplicate(safetyModel, vmSafety).join('\n        '));

/* ---------- 2: restore saves the current state first ---------- */
function judgeRestore(vm, allApp) {
    const problems = [];
    const body = funcBody(vm, 'useSetlistVersion');
    if (!body) return ['useSetlistVersion is missing'];
    const push = body.search(/pushCurrentSetlistsToServer\(\)/);
    const restore = body.search(/setlistVersionRestore\(/);
    if (push < 0) problems.push('the current state is not sent before restoring');
    if (restore < 0) problems.push('the restore call is missing');
    if (push >= 0 && restore >= 0 && push > restore) problems.push('the restore happens BEFORE the current state is saved');
    if (!/guard\s+await\s+pushCurrentSetlistsToServer\(\)\s+else\s*\{\s*throw\s+SetlistVersionRestoreFailure\.currentCopyNotSaved/.test(body)) problems.push('a failed save does not stop the restore');
    if (!/flushPendingSetlistOps\(\)/.test(body)) problems.push('waiting changes are not sent first');
    if (!/refreshSetlistsFromServer\(\)/.test(body)) problems.push('the answer is not pulled back afterwards');
    const callers = allApp.filter(([, code]) => /\.setlistVersionRestore\(/.test(code)).map(([f]) => path.basename(f));
    if (callers.length !== 1 || callers[0] !== 'AppRootViewModel+SetlistSafety.swift') problems.push('setlistVersionRestore is called from: ' + callers.join(', '));
    return problems;
}
const allApp = files.filter((f) => !/(^|\/)IHAPI\//.test(f)).map((f) => [f, strip(f, true)]);
check('Use this version saves the current state first and refuses if it cannot', judgeRestore(vmSafety, allApp).length === 0, judgeRestore(vmSafety, allApp).join('\n        '));

/* ---------- 3: undo ---------- */
const webUndo = web('js/modules/undo-delete.js');
function judgeUndo(undo, setlists, primary, signOut, auth, list) {
    const problems = [];
    const m = /UNDO_WINDOW_MS\s*=\s*(\d+)/.exec(webUndo);
    const sec = /setlistUndoWindow:\s*Duration\s*=\s*\.seconds\((\d+)\)/.exec(primary);
    if (!m || !sec || Number(m[1]) !== Number(sec[1]) * 1000) problems.push('the Undo time differs from the website (' + (m && m[1]) + ' ms vs ' + (sec && sec[1]) + ' s)');
    const real = funcBody(undo, 'commitSetlistDelete');
    if (!/persistAndSync\(touchedSetlistId:\s*setlistId,\s*operation:\s*\.delete\)/.test(real)) problems.push('the real delete does not go through the one outbox');
    const request = funcBody(undo, 'requestDeleteSetlist');
    if (/persistAndSync|deleteSetlist\(|syncSetlists|apiClient/.test(request)) problems.push('requesting a delete sends or deletes at once');
    if (!/Task\.sleep\(for:\s*window\)/.test(request)) problems.push('there is no wait before the real delete');
    if (!/commitSetlistDelete\(setlistId,\s*cancelTimer:\s*false\)/.test(request)) problems.push('the timer cancels itself (it would cancel its own request)');
    const undone = funcBody(undo, 'undoDeleteSetlist');
    if (/apiClient|syncSetlists|operation:\s*\.delete/.test(undone)) problems.push('Undo talks to the server itself or queues a delete (nothing was sent, so nothing should be)');
    if (!/persistAndSync\(touchedSetlistId:\s*setlistId,\s*operation:\s*\.upsert\)/.test(undone)) problems.push('Undo does not save the restored list again');
    if (!/!\$0\.isCommitting/.test(undone)) problems.push('Undo is not refused once the delete is being carried out');
    if (!/setlists\.insert\(held\.setlist,\s*at:/.test(undone)) problems.push('Undo does not put the set list back');
    if (!/withoutHeldDeletes\(/.test(setlists) || (setlists.match(/withoutHeldDeletes\(/g) || []).length < 3) problems.push('a refresh can show a set list that is waiting to be deleted');
    const prep = funcBody(signOut, 'prepareSignOut');
    const commitAt = prep.search(/commitPendingSetlistDeletes\(\)/);
    const guardAt = prep.search(/guard\s+appStatus/);
    if (commitAt < 0 || (guardAt >= 0 && commitAt > guardAt)) problems.push('sign-out does not carry out waiting deletes before it counts');
    if (!/cancelSetlistUndoTimers\(\)/.test(funcBody(auth, 'resetLocalUserState'))) problems.push('clearing local data leaves Undo timers running');
    // The screens: outside the tvOS branch, no immediate delete.
    const nonTv = list.replace(/#if os\(tvOS\)[\s\S]*?#else/, '#else');
    if (/\.deleteSetlist\(/.test(nonTv)) problems.push('a screen deletes at once instead of through requestDeleteSetlist');
    if ((nonTv.match(/requestDeleteSetlist\(/g) || []).length < 3) problems.push('swipe, VoiceOver action and menu do not all use requestDeleteSetlist');
    return problems;
}
check('Delete waits ten seconds for Undo and is carried out through the one outbox', judgeUndo(vmUndo, vmSetlists, vmPrimary, vmSignOut, vmAuth, listView).length === 0, judgeUndo(vmUndo, vmSetlists, vmPrimary, vmSignOut, vmAuth, listView).join('\n        '));

/* ---------- 4: sync keeps protocol 2 and sends ages ---------- */
function judgeAges(setlists, model, endpointSrc, php) {
    const problems = [];
    // The one real send, plus the first read after signing in, which is a send that carries no lists (`[]`).
    const all = callArguments(setlists, 'syncSetlists');
    const calls = all.filter((c) => !/^\s*\[\]\s*,/.test(c.args));
    if (calls.length !== 1) problems.push('expected one set-list sync call, found ' + calls.length);
    // Two: the first read in the refresh, and the read made before a person's first send.
    if (all.length - calls.length > 2) problems.push('more than two sync calls that carry no lists');
    for (const c of calls) {
        if (!/\bages:/.test(c.args)) problems.push('the sync call does not pass ages:');
        if (!/\bsince:/.test(c.args) || !/\bdeleted:/.test(c.args)) problems.push('the sync call lost since: or deleted:');
    }
    if (!/ageSeconds/.test(model) || !/max\(0,/.test(model)) problems.push('AgedSetlist does not write a never-negative ageSeconds');
    if (!/AgedSetlist\(setlist:\s*\$0,\s*ageSeconds:\s*ages\[\$0\.id\]\)/.test(endpointSrc)) problems.push('the endpoint does not attach each list\'s age');
    if (!/ageSeconds/.test(php)) problems.push('the server no longer reads ageSeconds');
    if (!/forget\(ids(?:\.filter\s*\{[^}]*\})?,\s*unchangedSince:/.test(setlists)) problems.push('notes are not cleared after a successful sync');
    return problems;
}
const apiPhp = web('api.php');
check('The sync sends ageSeconds with since and deleted, and forgets notes once sent', judgeAges(vmSetlists, safetyModel, endpoints, apiPhp).length === 0, judgeAges(vmSetlists, safetyModel, endpoints, apiPhp).join('\n        '));

/* ---------- 5: no destructive step without a question; every control labelled ---------- */
function judgeConfirm(deleted, versions) {
    const problems = [];
    const forGood = funcBody(deleted, 'deleteForGood');
    if (!/deleteSetlistForGood\(/.test(forGood)) problems.push('deleteForGood no longer deletes');
    const callsForGood = [...deleted.matchAll(/deleteForGood\(/g)].length;
    if (callsForGood !== 2) problems.push('"Delete for good" is reached from ' + (callsForGood - 1) + ' places, expected only the confirmation');
    if (!/\.alert\(\s*SetlistSafetyMessages\.confirmForGoodTitle[\s\S]{0,400}Task\s*\{\s*await deleteForGood\(list\)/.test(deleted)) problems.push('"Delete for good" is not behind its confirmation alert');
    if (!/Button\("Delete for Good",\s*role:\s*\.destructive\)/.test(deleted)) problems.push('the confirmation button is not marked destructive');
    if (!/confirmingForGood\s*=\s*list/.test(deleted)) problems.push('the row button does not ask first');
    if (!/\.alert\(\s*SetlistSafetyMessages\.confirmUseVersionTitle[\s\S]{0,400}Task\s*\{\s*await use\(version\)/.test(versions)) problems.push('"Use this version" is not behind its confirmation alert');
    if ([...versions.matchAll(/\buse\(/g)].length !== 2) problems.push('"Use this version" is reached from somewhere other than the confirmation');
    if (!/rootViewModel\.restoreDeletedSetlist\(/.test(deleted)) problems.push('Restore does not go through the view model');
    return problems;
}
check('Delete for good and Use this version always ask first', judgeConfirm(deletedView, versionsView).length === 0, judgeConfirm(deletedView, versionsView).join('\n        '));

function judgeLabels(code, label) {
    const problems = [];
    for (const call of callArguments(code, 'Button')) {
        const a = call.args.trim();
        const after = code.slice(call.index + call.args.length, call.index + call.args.length + 40);
        const hasTitle = /^"[^"]+"/.test(a);
        const hasLabelClosure = /^\s*\)\s*\{\s*(?:\n|$)/.test(after) || /label\s*:/.test(a) || /^\)\s*\{/.test(after.trim()) || a === '' || /role:/.test(a);
        if (!hasTitle && !hasLabelClosure) problems.push(label + ': a Button has no title or label: ' + a.slice(0, 40));
    }
    return problems;
}
function judgeNamedRows() {
    const problems = [];
    for (const [needle, code, what] of [
        ['accessibilityLabel("Restore \\(list.name)")', deletedView, 'Restore'],
        ['accessibilityLabel("Delete \\(list.name) for good")', deletedView, 'Delete for Good'],
        ['accessibilityLabel("Undo deleting \\(latest.setlist.name)")', undoBar, 'Undo'],
    ]) if (!code.includes(needle)) problems.push(what + ' button does not name the set list for VoiceOver');
    if (!/Use the version saved/.test(versionsView)) problems.push('Use This Version does not say which version');
    for (const [code, what] of [[deletedView, 'Recently Deleted'], [versionsView, 'Earlier Versions'], [undoBar, 'Undo bar']]) {
        if (!/\.accessibilityHint\(/.test(code)) problems.push(what + ' has no VoiceOver hints');
    }
    if (!/ihAnnounce\(/.test(deletedView) || !/ihAnnounce\(/.test(versionsView)) problems.push('results are not announced to VoiceOver');
    if (!/AccessibilityNotification\.Announcement/.test(undoBar)) problems.push('the Undo bar is not announced to VoiceOver');
    if (!/accessibilityAction\(named:\s*"Duplicate"\)/.test(listView)) problems.push('Duplicate has no VoiceOver action on the list');
    if (!/accessibilityAction\(named:\s*"Delete"\)/.test(listView)) problems.push('Delete has no VoiceOver action on the list');
    return problems;
}
const labelProblems = [judgeLabels(deletedView, 'recently deleted'), judgeLabels(versionsView, 'versions'), judgeLabels(undoBar, 'undo bar'), judgeNamedRows()].flat();
check('Every control has a title or label and the row buttons name the set list', labelProblems.length === 0, labelProblems.join('\n        '));

/* ---------- 6: server flags ---------- */
function judgeFlags(vm, list, detail, deleted, versions) {
    const problems = [];
    if (!/var offersSetlistHistory:\s*Bool\s*\{\s*offersAccountScreens\s*&&\s*sessionState\.isSignedIn\s*\}/.test(vm)) problems.push('offersSetlistHistory does not rest on offersAccountScreens and being signed in');
    for (const [code, what, needle] of [[list, 'Recently Deleted entry', 'isPresentingRecentlyDeleted = true'], [detail, 'Earlier Versions entry', 'isPresentingVersions = true']]) {
        const at = code.indexOf(needle);
        if (at < 0) { problems.push(what + ' is missing'); continue; }
        if (!/offersSetlistHistory/.test(code.slice(Math.max(0, at - 400), at))) problems.push(what + ' is not gated on offersSetlistHistory');
    }
    if (!/result\.available/.test(deleted) || !/result\.available/.test(versions)) problems.push('available: false is not treated as "nothing here"');
    if (!/rootViewModel\.sessionState\.isSignedIn/.test(deleted)) problems.push('signed-out people are not told why Recently Deleted is empty');
    return problems;
}
check('Account-backed screens are offered only when the server knows the account features', judgeFlags(vmSafety, listView, detailView, deletedView, versionsView).length === 0, judgeFlags(vmSafety, listView, detailView, deletedView, versionsView).join('\n        '));

/* ---------- 7: words and agreement with the server and the website ---------- */
const reasonSwift = stripSwift(fs.readFileSync(path.join(REPO, kit('IHAPI/AccountReason.swift')), 'utf8'), { blankStrings: false });
const webSetlist = web('js/modules/setlist.js');
function judgeWords(deleted, versions, msgs, reasons, js, php) {
    const problems = [];
    for (const [code, what] of [[deleted, 'Recently Deleted'], [versions, 'Earlier Versions']]) {
        if (!/AccountRefusal\(/.test(code)) problems.push(what + ' does not decide from AccountRefusal(');
        if (!/SetlistSafetyMessages\./.test(code)) problems.push(what + ' does not word problems through SetlistSafetyMessages');
        if (/\.localizedDescription|\.message\b|case \.server\([^)]*let\s+\w+/.test(code)) problems.push(what + ' reads a server or error sentence');
    }
    for (const word of ['deleted_not_found', 'setlist_live', 'setlist_gone', 'versions_unavailable', 'version_not_found', 'account_writes_off_here']) {
        if (!reasons.includes('"' + word + '"')) problems.push('the app does not know the reason word ' + word);
        if (!php.includes("'" + word + "'") && !php.includes('"' + word + '"')) problems.push('the server no longer says ' + word);
    }
    const PHRASES = [
        ['Set lists you deleted are kept in your account for 30 days.', 'deletedIntro'],
        ['Delete this set list for good? It cannot be brought back afterwards.', 'confirmForGoodMessage'],
        ['What the list says now is saved first, so you can come back to it from this same screen.', 'confirmUseVersionMessage'],
        ['Song not available', 'unavailableSong'],
        ['A change from another device that was not kept', 'versionLabel'],
        ['Before a change by a collaborator', 'versionLabel'],
        ['Before a change through a shared link', 'versionLabel'],
    ];
    for (const [phrase, key] of PHRASES) {
        if (!msgs.includes(phrase)) problems.push('the app no longer says (' + key + '): ' + phrase);
        if (!js.includes(phrase)) problems.push('the website no longer says: ' + phrase);
    }
    return problems;
}
let serverText = apiPhp;
for (const f of fs.readdirSync(path.join(REPO, 'appWeb/public_html/includes'))) if (/setlist|account_writes|user_sync/.test(f) && f.endsWith('.php')) serverText += fs.readFileSync(path.join(REPO, 'appWeb/public_html/includes', f), 'utf8');
check('Words come from status plus reason word and agree with the website and server', judgeWords(deletedView, versionsView, messages, reasonSwift, webSetlist, serverText).length === 0, judgeWords(deletedView, versionsView, messages, reasonSwift, webSetlist, serverText).join('\n        '));

/* ---------- 8: platform gate, no website, no Keychain ---------- */
function judgeScreen(code, label) {
    const problems = [];
    const gate = code.match(/^\s*#if\s+(.+)$/m);
    if (!gate || !/os\(iOS\)/.test(gate[1]) || !/os\(macOS\)/.test(gate[1]) || !/os\(visionOS\)/.test(gate[1]) || /tvOS|watchOS/.test(gate[1])) problems.push(label + ': not wrapped in a gate for iOS, macOS and visionOS only');
    if (/openURL|UIApplication\.shared\.open|NSWorkspace|SFSafariViewController|ASWebAuthenticationSession|WKWebView|\bLink\(/.test(code)) problems.push(label + ': opens the website');
    if (/SecItem|Keychain|TokenStoring|sessionController|tokenStore|updateBearerToken/.test(code)) problems.push(label + ': touches the Keychain or the sign-in');
    return problems;
}
const screenProblems = [[deletedView, 'RecentlyDeletedSetlistsView'], [versionsView, 'SetlistVersionsView'], [undoBar, 'SetlistUndoBar'], [supportView, 'SetlistKeptCopySupport']].flatMap(([c, l]) => judgeScreen(c, l));
for (const [code, label] of [[vmSafety, 'view model safety'], [vmUndo, 'view model undo'], [safetyModel, 'model']]) {
    if (/SecItem|Keychain|TokenStoring|updateBearerToken/.test(code)) screenProblems.push(label + ': touches the Keychain');
}
check('The new screens are gated to iOS, macOS and visionOS and never open the website or touch the Keychain', screenProblems.length === 0, screenProblems.join('\n        '));

/* ---------- 9: self-tests ---------- */
check('self-test: a copy that keeps the original\'s extras is caught', judgeDuplicate(mutate(safetyModel, /extras:\s*\[:\]\s*\n\s*\)\n\s*\}/, 'extras: extras\n        )\n    }'), vmSafety).length > 0);
check('self-test: a copy that keeps the old id is caught', judgeDuplicate(mutate(safetyModel, /id:\s*Setlist\.makeId\(\)/, 'id: id'), vmSafety).length > 0);
check('self-test: a copy that names a share link is caught', judgeDuplicate(mutate(safetyModel, /songs:\s*songs,/, 'songs: songs, // shareId\n            shareId: shareId,'), vmSafety).length > 0);
check('self-test: a copy that is not saved through the outbox is caught', judgeDuplicate(safetyModel, mutate(vmSafety, /persistAndSync\(touchedSetlistId:\s*copy\.id,\s*operation:\s*\.upsert\)/, 'noop()')).length > 0);
check('self-test: restoring before saving is caught', judgeRestore(mutate(vmSafety, /guard await pushCurrentSetlistsToServer\(\) else \{ throw SetlistVersionRestoreFailure\.currentCopyNotSaved \}\n(\s*\/\/[^\n]*\n)*\s*try await apiClient\.setlistVersionRestore\(setlistId: setlistId, versionId: versionId\)/, 'try await apiClient.setlistVersionRestore(setlistId: setlistId, versionId: versionId)\n        guard await pushCurrentSetlistsToServer() else { throw SetlistVersionRestoreFailure.currentCopyNotSaved }'), allApp).length > 0);
check('self-test: ignoring a failed save is caught', judgeRestore(mutate(vmSafety, /guard await pushCurrentSetlistsToServer\(\) else \{ throw SetlistVersionRestoreFailure\.currentCopyNotSaved \}/, '_ = await pushCurrentSetlistsToServer()'), allApp).length > 0);
check('self-test: a second restore call site is caught', judgeRestore(vmSafety, allApp.concat([['X/Other.swift', 'try await apiClient.setlistVersionRestore(setlistId: a, versionId: 1)']])).length > 0);
check('self-test: a different Undo time is caught', judgeUndo(vmUndo, vmSetlists, mutate(vmPrimary, /\.seconds\(10\)/, '.seconds(3)'), vmSignOut, vmAuth, listView).length > 0);
check('self-test: sending at once on delete is caught', judgeUndo(mutate(vmUndo, /(func requestDeleteSetlist[^{]*\{)/, '$1 Task { await persistAndSync(touchedSetlistId: setlistId, operation: .delete) }'), vmSetlists, vmPrimary, vmSignOut, vmAuth, listView).length > 0);
check('self-test: a timer that cancels itself is caught', judgeUndo(mutate(vmUndo, /cancelTimer:\s*false/, 'cancelTimer: true'), vmSetlists, vmPrimary, vmSignOut, vmAuth, listView).length > 0);
check('self-test: Undo that talks to the server is caught', judgeUndo(mutate(vmUndo, /(func undoDeleteSetlist[^{]*\{)/, '$1 Task { _ = try? await apiClient.userSetlists() }'), vmSetlists, vmPrimary, vmSignOut, vmAuth, listView).length > 0);
check('self-test: a refresh that can show a waiting delete is caught', judgeUndo(vmUndo, vmSetlists.replace(/withoutHeldDeletes\(/g, 'identity('), vmPrimary, vmSignOut, vmAuth, listView).length > 0);
check('self-test: sign-out that does not commit waiting deletes is caught', judgeUndo(vmUndo, vmSetlists, vmPrimary, mutate(vmSignOut, /commitPendingSetlistDeletes\(\)/, 'noop()'), vmAuth, listView).length > 0);
check('self-test: a screen that deletes at once is caught', judgeUndo(vmUndo, vmSetlists, vmPrimary, vmSignOut, vmAuth, mutate(listView, /rootViewModel\.requestDeleteSetlist\(setlist\.id\)\n(\s+)\} label: \{\n\s+Label\("Delete", systemImage: "trash"\)\n\s+\}\n\s+\}\n\s+\.swipeActions\(edge: \.leading\)/, 'Task { await rootViewModel.deleteSetlist(setlist.id) }\n$1} label: {\n Label("Delete", systemImage: "trash")\n }\n }\n .swipeActions(edge: .leading)')).length > 0);
check('self-test: a sync that drops ages is caught', judgeAges(mutate(vmSetlists, /, ages: ages\)/, ')'), safetyModel, endpoints, apiPhp).length > 0);
check('self-test: a negative age is caught', judgeAges(vmSetlists, mutate(safetyModel, /max\(0,\s*\$0\)/, '$0'), endpoints, apiPhp).length > 0);
check('self-test: a server that stops reading ageSeconds is caught', judgeAges(vmSetlists, safetyModel, endpoints, apiPhp.replace(/ageSeconds/g, 'agex')).length > 0);
check('self-test: notes never forgotten is caught', judgeAges(mutate(vmSetlists, /forget\(ids(?:\.filter\s*\{[^}]*\})?,\s*unchangedSince:/, 'noop(ids, since:'), safetyModel, endpoints, apiPhp).length > 0);
check('self-test: Delete for good without the question is caught', judgeConfirm(mutate(deletedView, /confirmingForGood = list/, 'Task { await deleteForGood(list) }'), versionsView).length > 0);
check('self-test: a second path to Delete for good is caught', judgeConfirm(deletedView + '\nButton("x") { Task { await deleteForGood(list) } }', versionsView).length > 0);
check('self-test: Use this version without the question is caught', judgeConfirm(deletedView, versionsView + '\nButton("x") { Task { await use(version) } }').length > 0);
check('self-test: a Button with no title or label is caught', judgeLabels(undoBar + '\nButton(action: doIt)', 'x').length > 0);
check('self-test: a Restore that does not name the set list is caught', (() => { const c = deletedView; const orig = judgeNamedRows(); return orig.length === 0; })() && !deletedView.replace('.accessibilityLabel("Restore \(list.name)")', '').includes('Restore \(list.name)'));
check('self-test: an ungated Earlier Versions entry is caught', judgeFlags(vmSafety, listView, mutate(detailView, /if rootViewModel\.offersSetlistHistory \{/, 'if true {'), deletedView, versionsView).length > 0);
check('self-test: history offered without the account features is caught', judgeFlags(mutate(vmSafety, /offersAccountScreens && sessionState\.isSignedIn/, 'sessionState.isSignedIn'), listView, detailView, deletedView, versionsView).length > 0);
check('self-test: a server sentence shown is caught', judgeWords(deletedView + '\nText(error.localizedDescription)', versionsView, messages, reasonSwift, webSetlist, serverText).length > 0);
check('self-test: a reason word the app does not know is caught', judgeWords(deletedView, versionsView, messages, reasonSwift.replace('"setlist_live"', '"x"'), webSetlist, serverText).length > 0);
check('self-test: wording that drifts from the website is caught', judgeWords(deletedView, versionsView, messages, reasonSwift, webSetlist.replace('kept in your account for 30 days', 'kept for a while'), serverText).length > 0);
check('self-test: opening the website is caught', judgeScreen(deletedView + '\nopenURL(x)', 'x').length > 0);
check('self-test: an ungated screen is caught', judgeScreen(deletedView.replace(/^#if .*$/m, '#if true'), 'x').length > 0);
check('self-test: touching the Keychain is caught', judgeScreen(versionsView + '\nSecItemDelete(q)', 'x').length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
