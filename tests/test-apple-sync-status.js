/**
 * tests/test-apple-sync-status.js - the Apple sync status line, paused banner and "add this device's items?"
 * question keep their promises (accounts phase A6, #2300; rules #35, #54, #56, #60; D-036)
 *
 * ELI5
 * ----
 * The app now says in plain words whether your changes are saved, stops sending while saving is paused, and asks
 * before mixing what is on this device with an account. The easy mistakes: a second hidden queue of changes; old
 * queue, hold or change-number code creeping back; a second place that writes the saved items or applies an
 * answer; a question whose "closed" or default answer sends or deletes something; a send path that ignores the
 * pause; a button with no spoken label; wording taken from the server's sentence. This guard reads the Swift
 * source and checks all of that, then breaks copies of the source to prove each check can fail.
 *
 * Detailed (rules #34, #35, #54)
 * ------------------------------
 * Files come from the tree (non-test app code); comments are stripped first.
 *   1. One count: the A6 files (SyncStatus*, MergeAsk*, HistoryPause*) declare no queue/outbox type or store key
 *      and read no old waiting list; the count goes through `countUnsentChanges`, which counts marked saved items,
 *      (a delete included) and the profile outbox. 1b: the old queue, hold, set-aside and change-number code is gone
 *      (names found anywhere in app code fail), only the store's own extension files write the saved-item tables
 *      and every delete or update there names an owner, answers are applied only by the worker, and the screen's
 *      lists are assigned only by `show(_:)`.
 *   2. The question has no destructive default: in `decideAfterSignIn` the ask branch returns before any finish
 *      step; closing the alert answers "keep on device" and the alert has exactly two buttons; "keep" saves a
 *      copy (set-aside) before it clears anything and stops if that fails; "add" enqueues before it replaces.
 *   3. Paused stops sends: every function that calls a send (favourites, set lists, profile settings) checks
 *      `sendsAreHeld` / `writesPausedNow`; the pause is the explicit `accountWrites == false`; the three
 *      endpoints carry `capturesRefusalReason`.
 *   4. Words: no `localizedDescription` or server-sentence matching in the A6 files; the refusal comes from
 *      `AccountRefusal`.
 *   5. Labels: every Button and Toggle in the A6 views has `.accessibilityHint(`; no fixed font sizes and no
 *      one-line limits (Larger Text).
 *   6. Sign-out closes the account on the device. Also: the "Not saved" label is drawn on the set-list row and the
 *      detail screen, the "Connecting" line has its words, and the device-items hint says they are not sent anywhere.
 *   7. Self-tests: every rule is run on a broken copy and must report a problem.
 *
 * Usage: node tests/test-apple-sync-status.js
 */
import { appSwiftFiles, read, stripSwift, callArguments, braceBlock, selfTest } from './lib/swift-source.js';

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 900) : ''));
}

const files = appSwiftFiles();
const strip = (rel, blank = false) => stripSwift(read(rel), { blankStrings: blank });
const mutate = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };
const find = (name) => { const f = files.find((x) => x.endsWith('/' + name)); if (!f) throw new Error('missing ' + name); return f; };
function funcBody(code, name) {
    const at = code.search(new RegExp('func\\s+' + name + '\\s*[<(]'));
    if (at < 0) return '';
    const open = code.indexOf('{', code.indexOf(')', at));
    const blk = open < 0 ? null : braceBlock(code, open);
    return blk ? blk.text : '';
}
/** The body of the function that contains `index`. */
function enclosingBody(code, index) {
    let at = -1;
    const re = /func\s+[A-Za-z0-9_]+\s*[<(]/g;
    let m;
    while ((m = re.exec(code)) !== null && m.index < index) at = m.index;
    if (at < 0) return '';
    const open = code.indexOf('{', code.indexOf(')', at));
    const blk = open < 0 ? null : braceBlock(code, open);
    return blk && index < blk.end ? blk.text : '';
}

const a6Files = files.filter((f) => /\/(SyncStatus|MergeAsk|HistoryPause)[A-Za-z]*\.swift$|AppRootViewModel\+(SyncStatus|MergeAsk)\.swift$|MergeAskStores\.swift$|HistoryPauseRow\.swift$/.test(f));
if (a6Files.length < 6) throw new Error('expected the A6 files in the tree, found ' + a6Files.length);
const a6 = a6Files.map((f) => [f, strip(f, false)]);
const vmMerge = strip(find('AppRootViewModel+MergeAsk.swift'));
const vmStatus = strip(find('AppRootViewModel+SyncStatus.swift'));
const vmAuth = strip(find('AppRootViewModel+Auth.swift'));
const views = strip(find('SyncStatusViews.swift'));
const pauseRow = strip(find('HistoryPauseRow.swift'));
const sendFiles = ['AppRootViewModel+Favorites.swift', 'AppRootViewModel+Setlists.swift', 'AppRootViewModel+ProfileSync.swift', 'AppRootViewModel+MergeAsk.swift'].map((n) => [n, strip(find(n))]);
const endpoints = ['FavoritesEndpoints.swift', 'SetlistsEndpoints.swift'].map((n) => strip(find(n)));

const featureFiles = files.filter((f) => /\/IHFeatures\/[^/]+\.swift$/.test(f));
const featureSrcAll = featureFiles.map((f) => [f.split('/').pop(), strip(f)]);
const workerSrc = strip(find('AccountSyncWorker.swift'));
const savedItemsSrc = strip(find('AppRootViewModel+SavedItems.swift'));
const profileSyncVm = strip(find('AppRootViewModel+ProfileSync.swift'));

/* ---------- 1: one count ---------- */
function judgeOneQueue(a6Sources, status) {
    const p = [];
    for (const [f, code] of a6Sources) {
        if (/\b(struct|class|enum|actor)\s+\w*(Queue|Outbox)\w*/.test(code)) p.push(f + ': declares a queue/outbox type');
        if (/pending(Favorite|Setlist)Ops\(/.test(code)) p.push(f + ': reads an old waiting list');
    }
    const count = funcBody(status, 'countUnsentChanges');
    if (!/savedFavoriteRows\([^)]*\)\.filter\(\\\.isMarked\)/.test(count)) p.push('countUnsentChanges does not count marked favourites');
    if (!/savedSetlistRows\([^)]*\)\.filter\(\\\.isMarked\)/.test(count) || /pendingSetlistDeletes/.test(count)) p.push('countUnsentChanges does not count marked set lists only (a waiting delete is a marked row; counting it again would count it twice)');
    if (!/profileSync\.pendingCount/.test(count)) p.push('countUnsentChanges does not count the profile outbox');
    if (!/countUnsentChanges\(/.test(funcBody(status, 'refreshSyncStatus'))) p.push('refreshSyncStatus does not use countUnsentChanges');
    return p;
}
check('There is one count of unsent changes: marked saved items (a delete included) and the profile outbox', judgeOneQueue(a6, vmStatus).length === 0, judgeOneQueue(a6, vmStatus).join('\n        '));

/* ---------- 1b: the old design is gone, and the saved items have one writer and one place that shows them ---------- */
const OLD_NAMES = /\b(DataOwnerStore|SetAsideStore|SetAsideItems|SetlistSyncStateStore|SetlistEditStampStore|setlistConflicts|sendsAreHeld|favoriteSeq|setlistSeq|noteSetlistChange|setOwnerUnknown|enqueuePending(?:Favorite|Setlist)Op|dequeuePending(?:Favorite|Setlist)Op|pendingFavoriteOps|pendingSetlistOps|favoriteToReplay)\b/;
const OLD_ROW_TYPES_ALLOWED = /\/(CachedFavorite|CachedSetlist|OfflineStore\+SavedItemsMigration)\.swift$/;
const appSources = files.map((f) => [f, strip(f)]);
function judgeOldGone(sources) {
    const p = [];
    if (sources.length < 100) p.push('found only ' + sources.length + ' source files; the finder is broken');
    for (const [f, code] of sources) {
        const m = code.match(OLD_NAMES);
        if (m) p.push(f.split('/').pop() + ': still uses the old name ' + m[1]);
        if (/\bPending(Favorite|Setlist)Op\b/.test(code) && !OLD_ROW_TYPES_ALLOWED.test(f)) p.push(f.split('/').pop() + ': uses an old waiting-list type outside the one-off copy');
    }
    return p;
}
check('The old queue, hold, set-aside and change-number code is gone', judgeOldGone(appSources).length === 0, judgeOldGone(appSources).join('\n        '));

const ITEM_TABLE = /\bsaved_(favorite|setlist)\b/;
const ITEM_TABLE_FILES = /\/(IHPersistence)\/(SavedItems|OfflineStore\+[A-Za-z]+)\.swift$/;
function judgeItemTables(sources) {
    const p = [];
    let statements = 0;
    for (const [f, raw] of sources) {
        if (ITEM_TABLE.test(raw) && !ITEM_TABLE_FILES.test(f)) p.push(f.split('/').pop() + ': touches a saved-item table outside the store\'s own files');
        for (const m of raw.matchAll(/(?:DELETE FROM|UPDATE)\s+saved_(?:favorite|setlist)\b[^"\n]*/g)) {
            statements++;
            if (!/\bowner\b/.test(m[0])) p.push(f.split('/').pop() + ': a delete or update that names no owner -> ' + m[0].slice(0, 80));
        }
    }
    if (statements < 6) p.push('found only ' + statements + ' deletes or updates on the saved-item tables; the finder is broken');
    return p;
}
const itemSources = files.map((f) => [f, stripSwift(read(f), { blankStrings: false })]);
check('Only the store writes the saved-item tables, and every delete or update names an owner', judgeItemTables(itemSources).length === 0, judgeItemTables(itemSources).join('\n        '));

const ANSWER_CALL = /\.apply(?:FavoriteAddAnswer|FavoriteRemovalAnswer|FavoritesRead|SetlistSendAnswer|SetlistRemovalAnswer|SetlistsRead)\(/;
function judgeOneApplier(sources) {
    const p = [];
    let calls = 0;
    for (const [f, code] of sources) {
        const n = (code.match(new RegExp(ANSWER_CALL.source, 'g')) || []).length;
        calls += n;
        if (n > 0 && !/\/AccountSyncWorker\.swift$/.test(f) && !/\/IHPersistence\//.test(f)) p.push(f.split('/').pop() + ': applies an account answer outside the worker');
    }
    if (calls < 5) p.push('found only ' + calls + ' answer applications; the finder is broken');
    return p;
}
check('Account answers are applied only by the one worker', judgeOneApplier(appSources).length === 0, judgeOneApplier(appSources).join('\n        '));

function judgeOneShower(sources) {
    const p = [];
    let at = 0;
    for (const [f, code] of sources) {
        if (!/\/IHFeatures\/AppRootViewModel[^/]*\.swift$/.test(f)) continue;
        const n = (code.match(/^\s*(?:favorites|setlists)\s*=[^=]/gm) || []).length;
        if (n === 0) continue;
        at += n;
        if (!/AppRootViewModel\+SavedItems\.swift$/.test(f) && !/AppRootViewModel\.swift$/.test(f)) p.push(f.split('/').pop() + ': assigns the favourites or set lists shown, outside show(_:)');
    }
    if (at < 2) p.push('found no assignment of the shown lists; the finder is broken');
    return p;
}
check('The favourites and set lists shown are assigned only by show(_:) (and its sign-out reset)', judgeOneShower(appSources).length === 0, judgeOneShower(appSources).join('\n        '));
check('self-test: an old store name coming back is caught', judgeOldGone(appSources.concat([['X/Y.swift', 'let s = SetAsideStore()']])).length > 0);
check('self-test: an old change-number name coming back is caught', judgeOldGone(appSources.concat([['X/Y.swift', 'var favoriteSeq = 0']])).length > 0);
check('self-test: an old waiting-list type outside the one-off copy is caught', judgeOldGone(appSources.concat([['X/Y.swift', 'let o: PendingFavoriteOp? = nil']])).length > 0);
check('self-test: a write to the saved-item table from the feature code is caught', judgeItemTables(itemSources.concat([['X/IHFeatures/Y.swift', 'sql: "DELETE FROM saved_favorite WHERE owner = ?"']])).length > 0);
check('self-test: a delete that names no owner is caught', judgeItemTables(itemSources.concat([['X/IHPersistence/OfflineStore+Z.swift', 'sql: "DELETE FROM saved_setlist"']])).length > 0);
check('self-test: an answer applied outside the worker is caught', judgeOneApplier(appSources.concat([['X/IHFeatures/Y.swift', 'try await store.applyFavoritesRead(openId: o, account: [])']])).length > 0);
check('self-test: a second place that assigns the shown lists is caught', judgeOneShower(appSources.concat([['X/IHFeatures/AppRootViewModel+Q.swift', '    favorites = []\n']])).length > 0);

/* ---------- 2: the question has no destructive default ---------- */
function judgeQuestion(merge, viewsSrc) {
    const p = [];
    const answer = funcBody(merge, 'answerMergeQuestion');
    const moves = (merge.match(/moveDeviceItemsToAccount\(/g) || []).length;
    // The one move lives in addDeviceItemsToAccount(); the question reaches it only after `guard choice == .add`, and the only other
    // way in is the Account screen's own "Add to My Account" button (`AccountView`, a deliberate press).
    if (moves !== 1 || !/func addDeviceItemsToAccount\(\)[\s\S]*moveDeviceItemsToAccount\(/.test(merge)) p.push('moving the device\'s items is not done in the one addDeviceItemsToAccount()');
    if (!/guard choice == \.add else \{ return \}\s*\n\s*await addDeviceItemsToAccount\(\)/.test(answer)) p.push('the question reaches the move without checking for the "add" answer');
    const alertAt = viewsSrc.search(/content\.alert\(/);
    const buttons = (viewsSrc.slice(alertAt).match(/\bButton\(/g) || []).length;
    if (buttons !== 2) p.push('the question has ' + buttons + ' buttons, not 2');
    const setter = (viewsSrc.slice(alertAt).match(/set:\s*\{[^\n]*\}/) || [''])[0];
    if (!/submitMergeAnswer\(\.keepOnDevice\)/.test(setter) || /\.add\b/.test(setter)) p.push('closing the question does not mean keep on device');
    const keepBtn = (viewsSrc.match(/Button\(MergeAskRules\.keepLabel[^\n]*/) || [''])[0];
    if (!/\.keepOnDevice/.test(keepBtn) || !/role:\s*\.cancel/.test(keepBtn)) p.push('the keep button is not the cancel button');
    return p;
}
check('The merge question never defaults to sending or moving', judgeQuestion(vmMerge, views).length === 0, judgeQuestion(vmMerge, views).join('\n        '));

/* ---------- 3: paused stops sends ---------- */
function judgePaused(sync, worker, profileVm, status, eps) {
    const p = [];
    if (!/worker\.run\(account: account, sending: !writesPausedNow\)/.test(sync)) p.push('the worker is not told to stop sending while saving is paused');
    const once = worker.slice(worker.indexOf('func once('));
    const sendAt = once.search(/\bif sending\b/);
    if (sendAt < 0 || (once.slice(sendAt).search(/send(Setlists?|Favorite)|\.send\(/) < 0)) p.push('the worker does not guard its sends with `sending`');
    if (!/sendsAreHeld|writesPausedNow/.test(funcBody(profileVm, 'runProfileSettingsSync'))) p.push('the shared-settings run does not check the pause');
    if (!/accountWrites\s*==\s*false/.test(status)) p.push('the pause is not the explicit accountWrites == false');
    for (const ep of ['favorites_sync', 'favorites_remove', 'user_setlists_sync']) {
        const code = eps.join('\n');
        const at = code.indexOf('"' + ep + '"');
        if (at < 0 || !/capturesRefusalReason:\s*true/.test(code.slice(at, at + 400))) p.push(ep + ' does not capture the refusal reason');
    }
    return p;
}
const jp = (o = {}) => judgePaused(o.sync || savedItemsSrc, o.worker || workerSrc, o.pvm || profileSyncVm, o.status || vmStatus, o.eps || endpoints);
check('Every send path stops while saving is paused', jp().length === 0, jp().join('\n        '));

/* ---------- 6: sign-out closes the account on the device ---------- */
function judgeLeave(auth) {
    const p = [];
    const reset = funcBody(auth, 'resetLocalUserState');
    const closer = funcBody(auth, 'closeOnDevice') || '';
    const leaveAt = /offlineStore\.leaveAccount\(openId:/.test(closer) ? reset.search(/closeOnDevice\(/) : -1;
    const stateAt = reset.search(/refreshAccountState\(\)/);
    if (leaveAt < 0) p.push('sign-out does not close the account on the device');
    else if (stateAt < leaveAt) p.push('sign-out re-reads the account state before closing it');
    return p;
}
check('Sign-out closes the account on the device', judgeLeave(vmAuth).length === 0, judgeLeave(vmAuth).join('\n        '));

/* ---------- 6b: the labels the person reads: Connecting, Not saved, and what keeping device items means ---------- */
const rulesSrc = strip(find('SyncStatusRules.swift'));
const statusSrc = strip(find('SyncStatusMonitor.swift'));
const listRowSrc = strip(find('SetlistsView.swift'));
const listDetailSrc = strip(find('SetlistDetailView.swift'));
function judgeLabelsShown(rules, monitorSrc, row, detail) {
    const p = [];
    if (!/connectingText\s*=\s*"Connecting to your account"/.test(rules)) p.push('the Connecting line has no words');
    if (!/state:\s*\.connecting/.test(rules)) p.push('the status line has no connecting state');
    if (!/notSavedLabel\s*=\s*"Not saved"/.test(rules)) p.push('the Not saved label has no words');
    if (!/SyncStatusRules\.notSavedLabel/.test(row)) p.push('the set-list row does not draw the Not saved label');
    if (!/SyncStatusRules\.notSavedLabel/.test(detail)) p.push('the set-list detail does not draw the Not saved label');
    if (!/isNotSaved\(setlistId:/.test(row) || !/isNotSaved\(setlistId:/.test(detail)) p.push('the label is not tied to the refused list');
    // Keeping items on the device means they are not sent anywhere; nothing may promise that they come back at sign-out.
    if (!/not sent anywhere/.test(monitorSrc)) p.push('the device-items question does not say they are not sent anywhere');
    if (/come back|returned to you|given back/i.test(monitorSrc)) p.push('the device-items wording promises a return at sign-out');
    return p;
}
const jl = (o = {}) => judgeLabelsShown(o.rules || rulesSrc, o.monitor || statusSrc, o.row || listRowSrc, o.detail || listDetailSrc);
check('Connecting and Not saved have their words and places, and the device-items wording is plain', jl().length === 0, jl().join('\n        '));
check('self-test: a row that stops drawing the Not saved label is caught', jl({ row: listRowSrc.replace(/SyncStatusRules\.notSavedLabel/g, '"x"') }).length > 0);
check('self-test: a detail screen that stops drawing the label is caught', jl({ detail: listDetailSrc.replace(/SyncStatusRules\.notSavedLabel/g, '"x"') }).length > 0);
check('self-test: a missing Connecting state is caught', jl({ rules: rulesSrc.replace(/state:\s*\.connecting/g, 'state: .idle') }).length > 0);
check('self-test: wording that promises items come back is caught', jl({ monitor: statusSrc + '\nlet x = "They come back when you sign out"' }).length > 0);

/* ---------- 6c: the privacy page's promise about held items matches the code ---------- */
import fs from 'node:fs';
import path from 'node:path';
import { REPO } from './lib/swift-source.js';
const holdSrc = strip(find('OfflineStore+AccountHold.swift'));
const privacyHtml = fs.readFileSync(path.join(REPO, 'appWeb', 'public_html', 'includes', 'pages', 'privacy.php'), 'utf8');
function judgePrivacyHold(hold, privacy) {
    const p = [];
    const days = (hold.match(/static let heldItemsDays\s*=\s*(\d+)/) || [])[1];
    if (!days) return ['the number of days held items are kept was not found'];
    const para = (privacy.match(/The iHymns apps for Apple devices\.[\s\S]*?<\/p>/) || [''])[0];
    if (!para) return ['the privacy page has no paragraph for the Apple apps'];
    if (!new RegExp('\\b' + days + ' days\\b').test(para)) p.push('the privacy page does not say ' + days + ' days');
    if (!/asks first/.test(para)) p.push('the privacy page does not say sign-out asks first');
    if (!/never sent anywhere/.test(para)) p.push('the privacy page does not say device-only items are never sent');
    return p;
}
check('The privacy page matches the held-items rule (days, owner only, sign-out asks)', judgePrivacyHold(holdSrc, privacyHtml).length === 0, judgePrivacyHold(holdSrc, privacyHtml).join('\n        '));
check('self-test: a changed number of days is caught', judgePrivacyHold(holdSrc.replace(/heldItemsDays\s*=\s*30/, 'heldItemsDays = 14'), privacyHtml).length > 0);
check('self-test: a missing Apple paragraph is caught', judgePrivacyHold(holdSrc, privacyHtml.replace('The iHymns apps for Apple devices.', 'x')).length > 0);

/* ---------- 7: self-tests ---------- */
check('self-test: a second queue type is caught', judgeOneQueue(a6.concat([['X/SyncStatusQueue.swift', 'struct SyncQueue {}']]), vmStatus).length > 0);
check('self-test: a count that skips the profile outbox is caught', judgeOneQueue(a6, mutate(vmStatus, /profileSync\.pendingCount/, 'zzz')).length > 0);
check('self-test: a count that counts every row (not only marked) is caught', judgeOneQueue(a6, mutate(vmStatus, /savedFavoriteRows\(owner: account\.owner\)\.filter\(\\\.isMarked\)/, 'savedFavoriteRows(owner: account.owner)')).length > 0);
check('self-test: a delete counted twice is caught', judgeOneQueue(a6, mutate(vmStatus, /lists,\s*settings:/, 'lists + pendingSetlistDeletes.count, settings:')).length > 0);
check('self-test: a read of an old waiting list is caught', judgeOneQueue(a6.concat([['X/SyncStatusX.swift', 'let x = try await offlineStore.pendingFavoriteOps()']]), vmStatus).length > 0);
check('self-test: moving the device\'s items on any answer is caught', judgeQuestion(mutate(vmMerge, /guard choice == \.add else \{ return \}\n/, ''), views).length > 0);
check('self-test: closing the question as "add" is caught', judgeQuestion(vmMerge, mutate(views, /set: \{ if !\$0, monitor\.mergeQuestion != nil \{ rootViewModel\.submitMergeAnswer\(\.keepOnDevice\)/, 'set: { if !$0, monitor.mergeQuestion != nil { rootViewModel.submitMergeAnswer(.add)')).length > 0);
check('self-test: a third button is caught', judgeQuestion(vmMerge, views.replace(/(\} message:)/, 'Button("Replace") { }\n$1')).length > 0);
check('self-test: a worker that sends while paused is caught', jp({ sync: mutate(savedItemsSrc, /sending: !writesPausedNow/, 'sending: true') }).length > 0);
check('self-test: a worker whose sends ignore `sending` is caught', jp({ worker: workerSrc.replace(/\bif sending\b/g, 'if true') }).length > 0);
check('self-test: a settings run that ignores the pause is caught', jp({ pvm: profileSyncVm.replace(/sendsAreHeld|writesPausedNow/g, 'true') }).length > 0);
check('self-test: a loosened pause test is caught', jp({ status: vmStatus.replace('accountWrites == false', 'accountWrites != true') }).length > 0);
check('self-test: an endpoint that loses the reason is caught', jp({ eps: endpoints.map((e) => e.replace(/capturesRefusalReason:\s*true/g, 'capturesRefusalReason: false')) }).length > 0);
check('self-test: a server sentence shown is caught', judgeWords(a6.concat([['X/SyncStatusViews.swift', 'Text(error.localizedDescription)']])).length > 0);
check('self-test: a control without a hint is caught', judgeLabels([['x', 'Button("Go") { }\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n']]).length > 0);
check('self-test: a fixed font size is caught', judgeLabels([['x', 'Text("a").font(.system(size: 12))']]).length > 0);
check('self-test: a sign-out that does not close the account is caught', judgeLeave(mutate(vmAuth, /offlineStore\.leaveAccount\(openId:/, 'offlineStore.noop(openId:')).length > 0);

/* ---------- 4: words ---------- */
function judgeWords(sources) {
    const p = [];
    for (const [f, code] of sources) {
        if (/localizedDescription/.test(code)) p.push(f + ': shows a system/server sentence');
        if (/\.contains\("[^"]*"\)/.test(code.replace(/\.contains\("(Hide|Show)/g, ''))) p.push(f + ': matches on a sentence');
    }
    if (!/AccountRefusal/.test(sources.map((s) => s[1]).join('\n'))) p.push('no A6 file reads the refusal through AccountRefusal');
    return p;
}
check('Wording comes from status and reason words, never the server sentence', judgeWords(a6).length === 0, judgeWords(a6).join('\n        '));

/* ---------- 5: labels, Larger Text ---------- */
function judgeLabels(viewSources) {
    const p = [];
    for (const [f, code] of viewSources) {
        const lines = code.split('\n');
        lines.forEach((l, i) => {
            if (/\b(Button|Toggle)\(/.test(l)) {
                const near = lines.slice(i, i + 8).join('\n');
                if (!/\.accessibilityHint\(/.test(near)) p.push(f + ' line ' + (i + 1) + ': a control has no hint');
            }
        });
        if (/\.font\(\.system\(size:/.test(code)) p.push(f + ': a fixed font size');
        if (/\.lineLimit\(1\)/.test(code)) p.push(f + ': a one-line limit');
    }
    return p;
}
const viewPair = [['SyncStatusViews.swift', views], ['HistoryPauseRow.swift', pauseRow]];
check('Every control has a hint, and Larger Text is not blocked', judgeLabels(viewPair).length === 0, judgeLabels(viewPair).join('\n        '));


/* ---------- 8: every request to the account that is followed by a write checks the sign-in number ---------- */
// The sites are FOUND from the source: any function in IHFeatures that awaits a call to the account (apiClient,
// sessionController, profileSync.sync) and afterwards writes to the device, queues, records a result or sends on.
const REQUEST_AT = /await\s+(?:[A-Za-z_.]*\.)?(?:apiClient|sessionController)\.\w+\(|await\s+profileSync\.sync\(/;
const WRITE_AFTER = /\b(?:currentUser|appStatus|favorites|setlists|captchaConfig|recentlyViewedSongs|sessionState)\s*=[^=]|offlineStore\.(?:upsert|replace|enqueue|dequeue|clear|delete|remove)\w*\(|recentlyViewedStore\.(?:remove|clear|record|add)\w*\(|noteSync(?:Success|Failure)\(|syncMonitor\.(?:noteSuccess|noteFailure|failure)|applyContentScope\(|resetLocalUserState\(/;
const SIGNIN_NUMBER_ALLOWED = {
    'AppRootViewModel+Auth.swift:signOut': 'the request ends the sign-in itself; clearing the device afterwards is the point',
    'AppRootViewModel+Auth.swift:deleteAccount': 'the request ends the account and its sign-in; clearing the device afterwards is the point',
    'AppRootViewModel+AccountDeletion.swift:deleteAccount': 'the request ends the account and its sign-in; clearing the device afterwards is the point',
    'AppRootViewModel+DeviceSignIn.swift:signOutEverywhere': 'the request ends this sign-in too; clearing the device afterwards is the point',
    'AppRootViewModel+Launch.swift:performLaunchRestore': 'runs once at launch and makes the sign-in itself; nothing is sent or replaced until the worker has opened the account',
    'AppRootViewModel+ContentScope.swift:clearContentScopeAtSignOut': 'it is the clearing that follows a sign-out; it writes nothing belonging to a person, and the status read at its end checks who is asking itself',
};
function requestSites(sources) {
    const sites = [];
    for (const [name, code] of sources) {
        const re = /func\s+([A-Za-z0-9_]+)\s*[<(]/g;
        let m;
        while ((m = re.exec(code)) !== null) {
            const open = code.indexOf('{', code.indexOf(')', m.index));
            const blk = open < 0 ? null : braceBlock(code, open);
            if (!blk) continue;
            const at = blk.text.search(REQUEST_AT);
            if (at < 0 || !WRITE_AFTER.test(blk.text.slice(at))) continue;
            sites.push({ key: name + ':' + m[1], checked: /sessionNumber/.test(blk.text.slice(at)) });
        }
    }
    return sites;
}
function judgeSignInNumber(sources, allowed) {
    const p = [];
    const sites = requestSites(sources);
    if (sites.length < 8) p.push('found only ' + sites.length + ' request sites; the finder is broken');
    for (const s of sites) if (!s.checked && !allowed[s.key]) p.push(s.key + ' writes after a request to the account without checking the sign-in number');
    for (const key of Object.keys(allowed)) if (!sites.some((s) => s.key === key && !s.checked)) p.push('allow-list entry no longer needed or unknown: ' + key);
    return p;
}
const featureSources = files.filter((f) => /\/IHFeatures\/[^/]+\.swift$/.test(f)).map((f) => [f.split('/').pop(), strip(f)]);
check('Every request to the account that is followed by a write checks the sign-in number (or is listed with a reason)', judgeSignInNumber(featureSources, SIGNIN_NUMBER_ALLOWED).length === 0, judgeSignInNumber(featureSources, SIGNIN_NUMBER_ALLOWED).join('\n        '));
const mutateSource = (file, from, to) => featureSources.map(([n, c]) => (n === file ? [n, mutate(c, from, to)] : [n, c]));
check('self-test: a refresh of the current person without the check is caught', judgeSignInNumber(mutateSource('AppRootViewModel+Auth.swift', /guard session == syncMonitor\.sessionNumber else \{ return \}\n(\s*if rejected)/, '$1'), SIGNIN_NUMBER_ALLOWED).length > 0);
check('self-test: a new function that writes after a request with no check is caught', judgeSignInNumber(featureSources.concat([['AppRootViewModel+New.swift', 'extension AppRootViewModel { func pull() async { let r = try? await apiClient.favorites()\n favorites = r ?? [] } }']]), SIGNIN_NUMBER_ALLOWED).length > 0);
check('self-test: an allow-list entry for a function that is checked is caught', judgeSignInNumber(featureSources, { ...SIGNIN_NUMBER_ALLOWED, 'AppRootViewModel+Favorites.swift:flushPendingFavoriteOps': 'x' }).length > 0);
check('self-test: removing a listed reason makes its site fail', judgeSignInNumber(featureSources, Object.fromEntries(Object.entries(SIGNIN_NUMBER_ALLOWED).filter(([k]) => !k.endsWith('performLaunchRestore')))).length > 0);

/* ---------- 9: a function that makes more than one request to the account checks the sign-in number between them ---------- */
// Found from the source. The requests are the ones that go to the account (apiClient, sessionController, the
// shared-settings run) plus the two helpers that are requests themselves (reading who is signed in). Two rules for any
// function with two or more of them: (1) the sign-in number is noted BEFORE the first one, and (2) it is checked in the
// text between each pair. Reading or setting something the client holds itself (the install id, which sign-in it has,
// what an answer said) sends nothing, so it is not counted. Requests that are alternatives (separate `case` branches) are one request at a time.
const ANY_REQUEST = /await\s+(?:[A-Za-z_.]*\.)?(?:apiClient|sessionController)\.(?!installIdIfAvailable|currentSignIn|takeHeardLicensed|setDeviceSignInEnabled)\w+\(|await\s+profileSync\.sync\(|await\s+(?:self\.)?(?:resolveUnknownOwner|refreshCurrentUser|sendFavoriteAdds)\(/g;
const MULTI_REQUEST_ALLOWED = {
    'AppRootViewModel+Profile.swift:chooseAvatarService': 'the second call re-reads the current person for whoever is signed in then, and writes only for the sign-in it started under',
    'AppRootViewModel+Profile.swift:uploadAvatarPhoto': 'the second call re-reads the current person for whoever is signed in then, and writes only for the sign-in it started under',
    'AppRootViewModel+Profile.swift:removeAvatarPhoto': 'the second call re-reads the current person for whoever is signed in then, and writes only for the sign-in it started under',
};
function multiRequestSites(sources) {
    const sites = [];
    for (const [name, code] of sources) {
        const re = /func\s+([A-Za-z0-9_]+)\s*[<(]/g;
        let m;
        while ((m = re.exec(code)) !== null) {
            const open = code.indexOf('{', code.indexOf(')', m.index));
            const blk = open < 0 ? null : braceBlock(code, open);
            if (!blk) continue;
            const hits = [...blk.text.matchAll(ANY_REQUEST)].map((x) => x.index);
            if (hits.length < 2) continue;
            const problems = [];
            if (!/sessionNumber/.test(blk.text.slice(0, hits[0]))) problems.push('does not note the sign-in number before its first request');
            for (let i = 0; i < hits.length - 1; i++) {
                const between = blk.text.slice(hits[i], hits[i + 1]);
                if (/\bcase\s+[^\n:]*:/.test(between)) continue;   // alternatives: only one of them runs
                if (!/sessionNumber/.test(between)) problems.push('makes another request without checking the sign-in number after the one before it');
            }
            sites.push({ key: name + ':' + m[1], problems });
        }
    }
    return sites;
}
function judgeMultiRequest(sources, allowed) {
    const p = [];
    const sites = multiRequestSites(sources);
    if (sites.length < 3) p.push('found only ' + sites.length + ' multi-request functions; the finder is broken');
    for (const s of sites) for (const why of s.problems) if (!allowed[s.key]) p.push(s.key + ' ' + why);
    for (const key of Object.keys(allowed)) if (!sites.some((s) => s.key === key && s.problems.length > 0)) p.push('allow-list entry no longer needed or unknown: ' + key);
    return p;
}
check('Every function that makes several requests to the account notes the sign-in number first and checks it between them', judgeMultiRequest(featureSources, MULTI_REQUEST_ALLOWED).length === 0, judgeMultiRequest(featureSources, MULTI_REQUEST_ALLOWED).join('\n        '));
check('self-test: no check between the requests of a settings-style run is caught', judgeMultiRequest(featureSources.concat([['AppRootViewModel+New.swift', 'extension AppRootViewModel { func run() async { let session = syncMonitor.sessionNumber\n _ = try? await apiClient.favorites()\n _ = try? await apiClient.userSetlists() } }']]), MULTI_REQUEST_ALLOWED).length > 0);
check('self-test: a checked pair of requests passes', judgeMultiRequest(featureSources.concat([['AppRootViewModel+New.swift', 'extension AppRootViewModel { func run() async { let session = syncMonitor.sessionNumber\n _ = try? await apiClient.favorites()\n guard session == syncMonitor.sessionNumber else { return }\n _ = try? await apiClient.userSetlists() } }']]), MULTI_REQUEST_ALLOWED).length === 0);
check('self-test: an allow-list entry for a function that is checked is caught', judgeMultiRequest(featureSources, { ...MULTI_REQUEST_ALLOWED, 'AppRootViewModel+Favorites.swift:refreshFavoritesFromServer': 'x' }).length > 0);
check('self-test: removing a listed reason makes its site fail', judgeMultiRequest(featureSources, Object.fromEntries(Object.entries(MULTI_REQUEST_ALLOWED).filter(([k]) => !k.endsWith('uploadAvatarPhoto')))).length > 0);

/* ---------- 10: requests are tied to their sign-in inside the networking layer ---------- */
const apiClientSrc = strip(find('APIClient.swift'));
const netSrc = strip(find('APIClient+Networking.swift'));
const engineSrc = strip(find('ProfileSyncEngine.swift'));
const coordSrc = strip(find('ProfileSyncCoordinator.swift'));
const endpointSrc = strip(find('ProfileSyncEndpoints.swift'));
function judgeTied(api, net, engine, coord, endpoints) {
    const p = [];
    if (/\bprecondition\s*\(/.test(api)) p.push('APIClient still stops the app (precondition) instead of throwing');
    const once = funcBody(net, 'performOnce');
    if (!/throw APIError\.notSignedIn/.test(once) || !/expected\.token != bearerToken/.test(once)) p.push('performOnce does not refuse a missing or changed sign-in');
    const get = funcBody(net, 'performIdempotentGET');
    // #2607: a read that follows the reader asks as whoever is signed in at each try; every other read keeps the sign-in it started with.
    if (!/signedInAs:\s*asker\b/.test(get) || !/let asker = followsReader \? currentSignIn\(\) : startedWith/.test(get) || !/let startedWith = started \?\? currentSignIn\(\)/.test(get)) p.push('a retried read does not keep the sign-in it started with');
    if (!/signedInAs:\s*signedInAs/.test(endpoints)) p.push('the settings endpoints do not pass the sign-in on');
    // (`funcBody` stops at the first `)`, which here is inside the closure parameter, so slice from the declaration instead.)
    const sync = coord.slice(coord.indexOf('func sync('), coord.indexOf('func schedule('));
    if (!/currentSignIn\(\)/.test(sync) || !/profileSyncRead\(cursor: cursor, signedInAs: signIn\)/.test(sync) || !/profileSyncSend\(request, signedInAs: signIn\)/.test(sync)) p.push('a settings run does not use the sign-in it started with for every request');
    if (!/guard stillCurrent\(\)/.test(sync)) p.push('the coordinator records an outcome for a person who is no longer signed in');
    const run = funcBody(engine, 'sync');
    const landing = coord.slice(coord.indexOf('func land('), coord.indexOf('func takeOver('));
    if (!/ensureCurrent\(transport\)/.test(run) || /stateStore\.save/.test(run) || !/stillCurrent\(\)/.test(landing) || !/stateStore\.save\(state, userId: userId\)/.test(landing)) p.push('the settings run does not stop or skip saving after the sign-in changed');
    const pull = funcBody(engine, 'pull');
    if (!/ensureCurrent\(transport\)[\s\S]*transport\.read\(from\)[\s\S]*ensureCurrent\(transport\)/.test(pull)) p.push('the read loop does not check the sign-in around each read');
    const push = funcBody(engine, 'push');
    if (!/ensureCurrent\(transport\)[\s\S]*transport\.send\(request\)[\s\S]*ensureCurrent\(transport\)/.test(push)) p.push('the send loop does not check the sign-in around each send');
    return p;
}
check('Requests are tied to the sign-in they started with', judgeTied(apiClientSrc, netSrc, engineSrc, coordSrc, endpointSrc).length === 0, judgeTied(apiClientSrc, netSrc, engineSrc, coordSrc, endpointSrc).join('\n        '));
check('self-test: a precondition in the client is caught', judgeTied(apiClientSrc + '\nfunc x() { precondition(true, "x") }', netSrc, engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a retry that uses the current sign-in is caught', judgeTied(apiClientSrc, mutate(netSrc, /signedInAs:\s*asker\b/, 'signedInAs: nil'), engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: every read asking as whoever is signed in now is caught', judgeTied(apiClientSrc, mutate(netSrc, /followsReader \? currentSignIn\(\) : startedWith/, 'currentSignIn()'), engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a request that does not refuse a changed sign-in is caught', judgeTied(apiClientSrc, mutate(netSrc, /expected\.token != bearerToken/, 'false'), engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a settings send without the sign-in is caught', judgeTied(apiClientSrc, netSrc, engineSrc, mutate(coordSrc, /profileSyncSend\(request, signedInAs: signIn\)/, 'profileSyncSend(request)'), endpointSrc).length > 0);
check('self-test: no check around a send is caught', judgeTied(apiClientSrc, netSrc, mutate(engineSrc, /(reply = try await transport\.send\(request\)\n)\s*try await ensureCurrent\(transport\)\n/, '$1'), coordSrc, endpointSrc).length > 0);
check('self-test: saving the notebook after sign-out is caught', judgeTied(apiClientSrc, netSrc, engineSrc, mutate(coordSrc, /guard stateStore\.holder\(\) == \.held\(userId\), stillCurrent\(\) else \{ return false \}/, 'guard stateStore.holder() == .held(userId) else { return false }'), endpointSrc).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
