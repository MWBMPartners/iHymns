/**
 * tests/test-apple-sync-status.js - the Apple sync status line, paused banner and "add this device's items?"
 * question keep their promises (accounts phase A6, #2300; rules #35, #54, #56, #60; D-036)
 *
 * ELI5
 * ----
 * The app now says in plain words whether your changes are saved, stops sending while saving is paused, and asks
 * before mixing what is on this device with an account. The easy mistakes: a second hidden queue of changes; a
 * question whose "closed" or default answer sends or deletes something; a send path that ignores the pause; a
 * button with no spoken label; wording taken from the server's sentence. This guard reads the Swift source and
 * checks all of that, then breaks copies of the source to prove each check can fail.
 *
 * Detailed (rules #34, #35, #54)
 * ------------------------------
 * Files come from the tree (non-test app code); comments are stripped first.
 *   1. One queue: the A6 files (SyncStatus*, MergeAsk*, HistoryPause*) declare no queue/outbox type or store key
 *      and read no pending list themselves; the count goes through `countUnsentChanges`, which counts the three
 *      existing queues (favourite ops, set-list ops plus waiting deletes, profile outbox).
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
 *   6. Sign-out gives set-aside items back, and empties the box only when every one came back.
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

/* ---------- 1: one queue ---------- */
function judgeOneQueue(a6Sources, status) {
    const p = [];
    for (const [f, code0] of a6Sources) {
        // The one read-only look at the queues allowed outside the count: "does the device hold anything while the profile is unread?"
        const code = /MergeAsk\.swift$/.test(f) ? code0.replace(funcBody(code0, 'deviceHoldsItemsOrWaitingChanges'), '') : code0;
        if (/\b(struct|class|enum|actor)\s+\w*(Queue|Outbox)\w*/.test(code)) p.push(f + ': declares a queue/outbox type');
        if (/"[^"]*(Queue|Outbox|pendingOps)[^"]*"/i.test(code) && !/ProfileSync/.test(code)) p.push(f + ': names a queue store key');
        if (!/countUnsentChanges/.test(f) && /pending(Favorite|Setlist)Ops\(/.test(code) && !/AppRootViewModel\+SyncStatus\.swift$/.test(f)) p.push(f + ': reads a pending list itself');
    }
    const count = funcBody(status, 'countUnsentChanges');
    if (!/pendingFavoriteOps/.test(count)) p.push('countUnsentChanges does not count favourite ops');
    if (!/pendingSetlistOps/.test(count) || !/pendingSetlistDeletes/.test(count)) p.push('countUnsentChanges does not count set-list ops and waiting deletes');
    if (!/profileSync|outbox/i.test(count)) p.push('countUnsentChanges does not count the profile outbox');
    if (!/countUnsentChanges\(/.test(funcBody(status, 'refreshSyncStatus'))) p.push('refreshSyncStatus does not use countUnsentChanges');
    return p;
}
check('A6 adds no second queue, and the count uses the three existing ones', judgeOneQueue(a6, vmStatus).length === 0, judgeOneQueue(a6, vmStatus).join('\n        '));

/* ---------- 2: the question has no destructive default ---------- */
function judgeQuestion(merge, viewsSrc) {
    const p = [];
    const sync = funcBody(merge, 'decideAfterSignIn');
    const askAt = sync.search(/if ask\s*\{/);
    const finishAt = sync.search(/await finishSignInSync\(\)/);
    if (askAt < 0 || finishAt < 0) p.push('decideAfterSignIn lost its ask branch or finish step');
    else {
        const open = sync.indexOf('{', askAt);
        const blk = braceBlock(sync, open);
        if (!blk || !/\breturn\b/.test(blk.text)) p.push('the ask branch does not return before finishing');
        if (blk && /finishSignInSync|favoritesSync|syncSetlists|refresh(Favorites|Setlists)FromServer/.test(blk.text)) p.push('the ask branch sends or refreshes saved items');
        if (askAt > finishAt) p.push('the finish step comes before the ask');
    }
    const keep = funcBody(merge, 'keepDeviceItemsOnDevice');
    const firstClear = keep.search(/clear(Setlists|AllPendingSetlistOps|Favorites|All)\(/);
    const added = keep.search(/setAside\.add\(/);
    if (added < 0 || firstClear < 0 || added > firstClear) p.push('keep clears things before the copy is set aside');
    if (!/guard\s+syncMonitor\.setAside\.add\([^)]*\)\s*else\s*\{[^}]*return/s.test(keep)) p.push('keep does not stop when the copy could not be set aside');
    const add = funcBody(merge, 'addDeviceItemsToAccount');
    const enq = add.search(/enqueue|upsert/i);
    const repl = add.search(/replace(Setlists|Favorites)\(/);
    if (enq < 0) p.push('add does not queue the set lists first');
    if (repl >= 0 && enq > repl) p.push('add replaces before it queues');
    const alertAt = viewsSrc.search(/content\.alert\(/);
    const buttons = (viewsSrc.slice(alertAt).match(/\bButton\(/g) || []).length;
    if (buttons !== 2) p.push('the question has ' + buttons + ' buttons, not 2');
    const setter = (viewsSrc.slice(alertAt).match(/set:\s*\{[^\n]*\}/) || [''])[0];
    if (!/submitMergeAnswer\(\.keepOnDevice\)/.test(setter) || /\.add\b/.test(setter)) p.push('closing the question does not mean keep on device');
    const keepBtn = (viewsSrc.match(/Button\(MergeAskRules\.keepLabel[^\n]*/) || [''])[0];
    if (!/\.keepOnDevice/.test(keepBtn) || !/role:\s*\.cancel/.test(keepBtn)) p.push('the keep button is not the cancel button');
    return p;
}
check('The merge question never defaults to sending or deleting', judgeQuestion(vmMerge, views).length === 0, judgeQuestion(vmMerge, views).join('\n        '));

/* ---------- 3: paused stops sends ---------- */
function judgePaused(sources, status, eps) {
    const p = [];
    const calls = ['favoritesSyncOutcome', 'favoritesRemove', 'syncSetlists', 'profileSync.sync'];
    let seen = 0;
    for (const [name, code] of sources) {
        for (const c of calls) {
            for (const hit of callArguments(code, c)) {
                seen++;
                const body = enclosingBody(code, hit.index);
                if (!/sendsAreHeld|writesPausedNow/.test(body)) p.push(name + ': a function calling ' + c + ' does not check the pause');
            }
        }
    }
    if (seen < 5) p.push('only ' + seen + ' send calls found; the scan lost them');
    if (!/accountWrites\s*==\s*false/.test(status)) p.push('the pause is not the explicit accountWrites == false');
    if (!/sendsAreHeld[^\n]*decisionOpen/.test(status) || !/var decisionOpen[^\n]*mergeQuestion\s*!=\s*nil/.test(read('appApple/Packages/iHymnsKit/Sources/IHFeatures/SyncStatusMonitor.swift'))) p.push('an open question does not hold sends');
    for (const ep of ['favorites_sync', 'favorites_remove', 'user_setlists_sync']) {
        const code = eps.join('\n');
        const at = code.indexOf('"' + ep + '"');
        if (at < 0 || !/capturesRefusalReason:\s*true/.test(code.slice(at, at + 400))) p.push(ep + ' does not capture the refusal reason');
    }
    return p;
}
check('Every send path stops while saving is paused or the question is open', judgePaused(sendFiles, vmStatus, endpoints).length === 0, judgePaused(sendFiles, vmStatus, endpoints).join('\n        '));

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

/* ---------- 6: sign-out gives set-aside items back ---------- */
function judgeRestore(auth, merge) {
    const p = [];
    if (!/restoreSetAsideItems\(\)/.test(funcBody(auth, 'resetLocalUserState'))) p.push('sign-out does not give set-aside items back');
    const r = funcBody(merge, 'restoreSetAsideItems');
    if (!/if\s+allBack\s*\{\s*box\.clear\(\)\s*\}/.test(r)) p.push('the box is not emptied only when everything came back');
    return p;
}
check('Sign-out returns set-aside items and empties the box only when all came back', judgeRestore(vmAuth, vmMerge).length === 0, judgeRestore(vmAuth, vmMerge).join('\n        '));

/* ---------- 6b: the hold on saved items, from sign-in until the decision is made ---------- */
const monitorSrc = strip(find('SyncStatusMonitor.swift'));
const signOutSrc = strip(find('AppRootViewModel+SignOutCheck.swift'));
const setlistsSrc = strip(find('AppRootViewModel+Setlists.swift'));
const favouritesSrc = strip(find('AppRootViewModel+Favorites.swift'));
function judgeHold(monitor, status, merge, auth, signOut, setlists, favourites) {
    const p = [];
    const open = (monitor.match(/var decisionOpen[^\n]*/) || [''])[0];
    if (!/ownerUnknown/.test(open)) p.push('decisionOpen does not include an unknown owner');
    if (!/isDeciding/.test(open)) p.push('decisionOpen does not include the sign-in hold (isDeciding)');
    if (!/isAnswering/.test((status.match(/var sendsAreHeld[^\n]*/) || [''])[0])) p.push('sendsAreHeld does not include isAnswering');
    for (const [name, code, fn] of [['set lists', setlists, 'refreshSetlistsFromServer'], ['favourites', favourites, 'refreshFavoritesFromServer']]) {
        if (!/decisionOpen/.test(funcBody(code, fn))) p.push('the ' + name + ' refresh does not check the hold');
    }
    const after = funcBody(merge, 'syncAfterSignIn');
    const firstAwait = after.indexOf('await');
    const setAt = after.search(/isDeciding\s*=\s*true/);
    if (setAt < 0 || (firstAwait >= 0 && setAt > firstAwait)) p.push('syncAfterSignIn does not start the hold before its first await');
    if (!/isDeciding\s*=\s*false/.test(funcBody(merge, 'decideAfterSignIn'))) p.push('the hold is not released when the decision is made');
    if (!/isDeciding\s*=\s*false/.test(funcBody(auth, 'resetLocalUserState'))) p.push('sign-out does not release the hold');
    if (!/ownerUnknown/.test((monitor.match(/var deviceItemsUndecided[\s\S]*?\n    \}/) || [''])[0])) p.push('an unknown owner is not an undecided question at sign-out');
    if (!/deviceItemsUndecided/.test(funcBody(signOut, 'prepareSignOut'))) p.push('the sign-out check does not count undecided items');
    if (!/if syncMonitor\.deviceItemsUndecided\s*\{[\s\S]*?setAside\.add\(/.test(funcBody(auth, 'resetLocalUserState'))) p.push('sign-out does not set undecided items aside');
    if (!/noteSyncFailure\(APIErrorPlaceholder\.unknownOwner\)/.test(funcBody(status, 'retrySync'))) p.push('Retry does not stay offered while the owner is unknown');
    return p;
}
check('Saved items are held from sign-in until the decision, and sign-out treats an unknown owner as a question', judgeHold(monitorSrc, vmStatus, vmMerge, vmAuth, signOutSrc, setlistsSrc, favouritesSrc).length === 0, judgeHold(monitorSrc, vmStatus, vmMerge, vmAuth, signOutSrc, setlistsSrc, favouritesSrc).join('\n        '));

/* ---------- 6c: a change is queued before anything can read who is signed in; the decision survives a restart ---------- */
const storesSrc = strip(find('MergeAskStores.swift'));
function judgeQueueFirstAndRestart(setlists, favourites, monitor, merge, auth, stores) {
    const p = [];
    const persist = funcBody(setlists, 'persistAndSync');
    const queueAt = persist.search(/enqueuePendingSetlistOp\(/);
    const pushAt = persist.search(/pushCurrentSetlistsToServer\(/);
    if (queueAt < 0 || pushAt < 0 || queueAt > pushAt) p.push('a set-list change is not queued before the push reads who is signed in');
    if (/if\s+operation\s*==\s*\.delete\s*\{[^}]*enqueuePendingSetlistOp/.test(persist)) p.push('the queueing is still only for deletes');
    for (const fn of ['addFavoriteOptimistically', 'removeFavoriteOptimistically']) {
        const body = funcBody(favourites, fn);
        const q = body.search(/enqueuePendingFavoriteOp\(/);
        const r = body.search(/resolveUnknownOwner\(\)/);
        if (q < 0 || r < 0 || q > r) p.push(fn + ' does not queue the change before reading who is signed in');
    }
    if (!/isDeciding\s*&&\s*owner\.ownerId\s*==\s*nil/.test((monitor.match(/var deviceItemsUndecided[\s\S]*?\n    \}/) || [''])[0])) p.push('the sign-in hold with no agreed owner is not an undecided question at sign-out');
    const reset = funcBody(auth, 'resetLocalUserState');
    const loadAt = reset.search(/loadSetlistsIfNeeded\(\)/);
    const aside = reset.search(/SetAsideItems\(setlists:/);
    if (loadAt < 0 || aside < 0 || loadAt > aside) p.push('sign-out does not read the saved lists before setting them aside');
    const hold = funcBody(merge, 'holdingDecision');
    const owedAt = hold.search(/setDecisionOwed\(\)/);
    const stepAt = hold.search(/try await step\(\)/);
    if (owedAt < 0 || stepAt < 0 || owedAt > stepAt) p.push('a hand sign-in does not save the "decision still owed" note before it starts');
    for (const fn of ['removeFavoriteOptimistically', 'addFavoriteOptimistically']) {
        const body = funcBody(favourites, fn);
        // The sign-in number is noted first (it must precede the first request); the change number is raised right after it.
        const lines = body.replace(/^\s*\{/, '').trim().split('\n').map((l) => l.trim()).filter(Boolean);
        if (/^let session = syncMonitor\.sessionNumber$/.test(lines[0] || '')) lines.shift();
        const firstLine = lines[0] || '';
        if (!/let seq = syncMonitor\.nextFavoriteSeq\(songId\)/.test(firstLine)) p.push(fn + ' does not raise the song\'s change number as its first line');
        const c = body.indexOf('catch');
        if (c < 0 || /enqueuePendingFavoriteOp\(/.test(body.slice(c))) p.push(fn + ' queues the change again when the send fails');
        if (/dequeuePendingFavoriteOp\(/.test(body.replace(/if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp\(songId: songId\) \}/g, ''))) p.push(fn + ' removes the queued entry without checking the change number');
        if (!/if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp/.test(body)) p.push(fn + ' has no guarded removal of the queued entry');
    }
    const flush = funcBody(favourites, 'flushPendingFavoriteOps');
    const copyAt = flush.search(/let counters = syncMonitor\.favoriteSeq/);
    const readQueueAt = flush.search(/offlineStore\.pendingFavoriteOps\(\)/);
    const seqAt = flush.search(/let seq = counters\[songId\]/);
    const sendAt = flush.search(/try await apiClient\.favorites/);
    const flushSessionAt = flush.search(/let session = syncMonitor\.sessionNumber/);
    if (copyAt < 0 || readQueueAt < 0 || copyAt > readQueueAt) p.push('the flush does not copy the change numbers before reading the queue');
    if (flushSessionAt < 0 || flushSessionAt > readQueueAt) p.push('the flush does not note the sign-in number before reading the queue');
    if (seqAt < 0 || sendAt < 0 || seqAt > sendAt || !/favoriteSeq\[songId\] != seq \{ continue \}/.test(flush)) p.push('the flush does not skip a song changed since the copy');
    const loopAt = flush.search(/for pendingOp in ops/);
    const beforeSend = flush.slice(loopAt, sendAt);
    if (!/guard session == syncMonitor\.sessionNumber else \{ return \}/.test(beforeSend)) p.push('the flush does not check the sign-in number before each send');
    const afterSend = flush.slice(sendAt);
    if (!/guard session == syncMonitor\.sessionNumber else \{ return \}[\s\S]*?dequeuePendingFavoriteOp/.test(afterSend)) p.push('the flush does not check the sign-in number after a send before removing the entry');
    if (/enqueuePendingFavoriteOp\(/.test(flush.slice(flush.indexOf('catch')))) p.push('the flush queues the change again when the send fails');
    if (/dequeuePendingFavoriteOp\(/.test(flush.replace(/if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp\(songId: songId\) \}/g, ''))) p.push('the flush removes the queued entry without checking the change number');
    for (const [src, fn, fetch, write] of [[favourites, 'refreshFavoritesFromServer', 'apiClient\\.favorites\\(\\)', 'replaceFavorites'], [setlists, 'refreshSetlistsFromServer', 'apiClient\\.userSetlists\\(\\)', 'replaceSetlists']]) {
        const body = funcBody(src, fn);
        const noteAt = body.search(/let session = syncMonitor\.sessionNumber/);
        const fetchAt = body.search(new RegExp(fetch));
        const writeAt = body.search(new RegExp(write));
        const checks = [...body.matchAll(/guard session == syncMonitor\.sessionNumber else \{ return \}/g)].map((m) => m.index);
        if (noteAt < 0 || fetchAt < 0 || noteAt > fetchAt) p.push(fn + ' does not note the sign-in number before asking the account');
        if (!checks.some((i) => i > fetchAt && i < writeAt)) p.push(fn + ' writes a reply without checking the sign-in number');
    }
    if (!/syncMonitor\.startNewSession\(\)/.test(funcBody(auth, 'resetLocalUserState'))) p.push('clearing the device\'s data does not raise the sign-in number');
    if (!/sessionNumber \+= 1/.test(monitor) || !/favoriteSeq = \[:\]/.test(monitor)) p.push('the sign-in number or the change numbers are not reset when the data is cleared');
    const decideBody = funcBody(merge, 'decideAfterSignIn');
    const ownerAt = decideBody.search(/owner\.setOwner\(userId\)/);
    const finishAt = decideBody.search(/await finishSignInSync\(\)/);
    if (ownerAt < 0 || finishAt < 0 || ownerAt > finishAt) p.push('the owner is not recorded before the sign-in sync starts');
    if (!/clearDecisionOwed\(\)/.test(funcBody(merge, 'decideAfterSignIn'))) p.push('the decision does not clear the "decision still owed" note');
    const decide = funcBody(merge, 'decideAfterSignIn');
    if (!/clearPendingAsk\(\)/.test(decide)) p.push('a decision that needs no question does not clear an old "question open" note');
    const restore = funcBody(auth, 'restoreSessionIfNeeded');
    if (!/syncAfterSignIn\(interactive:\s*syncMonitor\.owner\.decisionOwed\)/.test(restore)) p.push('a launch does not treat an owed decision as a hand sign-in');
    const holdAt = restore.search(/isDeciding\s*=\s*true/);
    const firstAwait = restore.indexOf('await');
    if (holdAt < 0 || (firstAwait >= 0 && holdAt > firstAwait) || !/defer\s*\{\s*syncMonitor\.isDeciding\s*=\s*false/.test(restore)) p.push('the restore is not wrapped in the hold from its start');
    if (!/ihDecisionOwedAfterSignIn/.test(stores) || !/var decisionOwed/.test(stores)) p.push('the "decision still owed" note is not kept on the device');
    if (!/removeObject\(forKey:\s*owedKey\)[\s\S]*?\}\s*\}/.test((stores.match(/func clearAll\(\)[\s\S]*?\n    \}/) || [''])[0]) && !/owedKey/.test((stores.match(/func clearAll\(\)[\s\S]*?\n    \}/) || [''])[0])) p.push('sign-out does not forget the "decision still owed" note');
    return p;
}
const qr = () => judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, vmMerge, vmAuth, storesSrc);
check('Changes are queued before the owner is read, and an owed decision survives a restart', qr().length === 0, qr().join('\n        '));

/* ---------- 7: self-tests ---------- */
check('self-test: a second queue type is caught', judgeOneQueue(a6.concat([['X/SyncStatusQueue.swift', 'struct SyncQueue {}']]), vmStatus).length > 0);
check('self-test: a count that skips the profile outbox is caught', judgeOneQueue(a6, vmStatus.replace(/profileSync|outbox/gi, 'zzz')).length > 0);
check('self-test: an ask branch that does not return is caught', judgeQuestion(mutate(vmMerge, /(monitor\.mergeQuestion = MergeQuestion[\s\S]*?await refreshSyncStatus\(\)\n\s*)return/, '$1'), views).length > 0);
check('self-test: closing the question as "add" is caught', judgeQuestion(vmMerge, mutate(views, /set: \{ if !\$0, monitor\.mergeQuestion != nil \{ rootViewModel\.submitMergeAnswer\(\.keepOnDevice\)/, 'set: { if !$0, monitor.mergeQuestion != nil { rootViewModel.submitMergeAnswer(.add)')).length > 0);
check('self-test: a third button is caught', judgeQuestion(vmMerge, views.replace(/(\} message:)/, 'Button("Replace") { }\n$1')).length > 0);
check('self-test: clearing before setting aside is caught', judgeQuestion(mutate(vmMerge, /(private func keepDeviceItemsOnDevice[^{]*\{)/, '$1 try? await offlineStore.clearSetlists()'), views).length > 0);
check('self-test: a push that ignores the pause is caught', judgePaused(sendFiles.map(([n, c]) => [n, c.replace(/sendsAreHeld/g, 'true')]), vmStatus, endpoints).length > 0);
check('self-test: a loosened pause test is caught', judgePaused(sendFiles, vmStatus.replace('accountWrites == false', 'accountWrites != true'), endpoints).length > 0);
check('self-test: an endpoint that loses the reason is caught', judgePaused(sendFiles, vmStatus, endpoints.map((e) => e.replace(/capturesRefusalReason:\s*true/g, 'capturesRefusalReason: false'))).length > 0);
check('self-test: a server sentence shown is caught', judgeWords(a6.concat([['X/SyncStatusViews.swift', 'Text(error.localizedDescription)']])).length > 0);
check('self-test: a control without a hint is caught', judgeLabels([['x', 'Button("Go") { }\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\n.padding()\nText("y")']]).length > 0);
check('self-test: a fixed font size is caught', judgeLabels([['x', 'Text("a").font(.system(size: 12))']]).length > 0);
check('self-test: a sign-out that forgets the set-aside items is caught', judgeRestore(vmAuth.replace(/restoreSetAsideItems\(\)/g, 'noop()'), vmMerge).length > 0);
check('self-test: a box emptied even when some did not come back is caught', judgeRestore(vmAuth, vmMerge.replace(/if\s+allBack\s*\{\s*box\.clear\(\)\s*\}/, 'box.clear()')).length > 0);
check('self-test: dropping the unknown owner from the hold is caught', judgeHold(mutate(monitorSrc, /(var decisionOpen[^\n]*?)\s*\|\|\s*ownerUnknown/, '$1'), vmStatus, vmMerge, vmAuth, signOutSrc, setlistsSrc, favouritesSrc).length > 0);
check('self-test: dropping isAnswering from the hold is caught', judgeHold(monitorSrc, mutate(vmStatus, /\s*\|\|\s*syncMonitor\.isAnswering(?=\s*\})/, ''), vmMerge, vmAuth, signOutSrc, setlistsSrc, favouritesSrc).length > 0);
check('self-test: dropping the hold check from the set-list refresh is caught', judgeHold(monitorSrc, vmStatus, vmMerge, vmAuth, signOutSrc, mutate(setlistsSrc, /!syncMonitor\.decisionOpen,\s*/, ''), favouritesSrc).length > 0);
check('self-test: dropping the set-aside step at sign-out is caught', judgeHold(monitorSrc, vmStatus, vmMerge, mutate(vmAuth, /if syncMonitor\.deviceItemsUndecided/, 'if syncMonitor.mergeQuestion != nil'), signOutSrc, setlistsSrc, favouritesSrc).length > 0);
check('self-test: dropping the sign-in hold is caught', judgeHold(mutate(monitorSrc, /ownerUnknown \|\| isDeciding/, 'ownerUnknown'), vmStatus, vmMerge, vmAuth, signOutSrc, setlistsSrc, favouritesSrc).length > 0);
check('self-test: starting the hold after the first await is caught', judgeHold(monitorSrc, vmStatus, mutate(vmMerge, /syncMonitor\.isDeciding = true[^\n]*\n(\s*)(await refreshCurrentUser)/, '$2\n$1syncMonitor.isDeciding = true'), vmAuth, signOutSrc, setlistsSrc, favouritesSrc).length > 0);

check('self-test: queueing a set-list change after the push is caught', judgeQueueFirstAndRestart(mutate(setlistsSrc, /(try\? await offlineStore\.enqueuePendingSetlistOp\(pendingOp\)\n)([\s\S]*?)(let succeeded = await pushCurrentSetlistsToServer\(\))/, '$2$3\n        $1'), favouritesSrc, monitorSrc, vmMerge, vmAuth, storesSrc).length > 0);
check('self-test: reading the owner before queueing a favourite add is caught', judgeQueueFirstAndRestart(setlistsSrc, mutate(favouritesSrc, /(try\? await offlineStore\.enqueuePendingFavoriteOp\(PendingFavoriteOp\(songId: songId, operation: \.add[^\n]*\n)(\s*await resolveUnknownOwner\(\)\n)/, '$2$1'), monitorSrc, vmMerge, vmAuth, storesSrc).length > 0);
check('self-test: reading the owner before queueing a favourite removal is caught', judgeQueueFirstAndRestart(setlistsSrc, mutate(favouritesSrc, /(\s*try\? await offlineStore\.enqueuePendingFavoriteOp\(PendingFavoriteOp\(songId: songId, operation: \.remove[^\n]*\n)([\s\S]*?)(\s*await resolveUnknownOwner\(\)\n)/, '$2$3$1'), monitorSrc, vmMerge, vmAuth, storesSrc).length > 0);
check('self-test: dropping the hold from the undecided test is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, mutate(monitorSrc, /\(isDeciding && owner\.ownerId == nil\)\s*\|\|\s*/, ''), vmMerge, vmAuth, storesSrc).length > 0);
check('self-test: not reading the saved lists before setting them aside is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, vmMerge, mutate(vmAuth, /await loadSetlistsIfNeeded\(\)\n(\s*let items)/, '$1'), storesSrc).length > 0);
check('self-test: not saving the owed note at the start of a hand sign-in is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, mutate(vmMerge, /syncMonitor\.owner\.setDecisionOwed\(\)/, 'noop()'), vmAuth, storesSrc).length > 0);
const J = (fav, set, mon, au) => judgeQueueFirstAndRestart(set || setlistsSrc, fav || favouritesSrc, mon || monitorSrc, vmMerge, au || vmAuth, storesSrc).length > 0;
check('self-test: queueing again in the favourite removal catch is caught', J(mutate(favouritesSrc, /(private func removeFavoriteOptimistically[\s\S]*?catch \{\n)/, '$1            try? await offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: songId, operation: .remove, favorite: nil))\n')));
check('self-test: queueing again in the favourite add catch is caught', J(mutate(favouritesSrc, /(private func addFavoriteOptimistically[\s\S]*?catch \{\n)/, '$1            try? await offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: songId, operation: .add, favorite: favorite))\n')));
check('self-test: an unguarded removal after the favourite removal send is caught', J(mutate(favouritesSrc, /(private func removeFavoriteOptimistically[\s\S]*?)if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ (try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp\(songId: songId\)) \}/, '$1$2')));
check('self-test: an unguarded removal after the favourite add send is caught', J(mutate(favouritesSrc, /(private func addFavoriteOptimistically[\s\S]*?)if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ (try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp\(songId: songId\)) \}/, '$1$2')));
check('self-test: an unguarded removal in the flush is caught', J(mutate(favouritesSrc, /(func flushPendingFavoriteOps[\s\S]*?)if (?:taken\.contains\(where: \{ \$0\.songId == songId \}\), )?(?:self\.)?syncMonitor\.favoriteSeq\[songId\] == seq \{ (try\? await (?:self\.)?offlineStore\.dequeuePendingFavoriteOp\(songId: songId\)) \}/, '$1$2')));
check('self-test: the flush copying the change numbers after reading the queue is caught', J(mutate(favouritesSrc, /(\s*let counters = syncMonitor\.favoriteSeq\n)(\s*guard let ops = try\? await offlineStore\.pendingFavoriteOps\(\) else \{ return \})/, '$2$1')));
check('self-test: a flush that does not skip a song changed since the copy is caught', J(mutate(favouritesSrc, /\s*if syncMonitor\.favoriteSeq\[songId\] != seq \{ continue \}/, '')));
check('self-test: a flush with no sign-in check before each send is caught', J(mutate(favouritesSrc, /(for pendingOp in ops \{\n)\s*guard session == syncMonitor\.sessionNumber else \{ return \}\n/, '$1')));
check('self-test: a flush with no sign-in check after a send is caught', J(mutate(favouritesSrc, /(try await apiClient\.favoritesRemove\(songId: songId\)\n)\s*guard session == syncMonitor\.sessionNumber else \{ return \}\n/, '$1')));
check('self-test: not raising the change number first in the removal is caught', J(mutate(favouritesSrc, /(private func removeFavoriteOptimistically\(_ songId: SongID\) async \{\n\s*let session = syncMonitor\.sessionNumber\n)\s*let seq = syncMonitor\.nextFavoriteSeq\(songId\)\n/, '$1        let seq = 0\n')));
check('self-test: not raising the change number first in the add is caught', J(mutate(favouritesSrc, /let seq = syncMonitor\.nextFavoriteSeq\(songId\)\n(\s*let existingTags)/, 'let seq = 0\n$1')));
check('self-test: dropping the sign-in number check from the favourites refresh is caught', J(mutate(favouritesSrc, /guard session == syncMonitor\.sessionNumber else \{ return \}\n(\s*try\? await offlineStore\.replaceFavorites)/, '$1')));
check('self-test: dropping the sign-in number check from the set-lists refresh is caught', J(null, mutate(setlistsSrc, /guard session == syncMonitor\.sessionNumber else \{ return \}\n(\s*try\? await offlineStore\.replaceSetlists)/, '$1')));
check('self-test: not noting the sign-in number in the favourites refresh is caught', J(mutate(favouritesSrc, /let session = syncMonitor\.sessionNumber\n/, '')));
check('self-test: not noting the sign-in number in the set-lists refresh is caught', J(null, mutate(setlistsSrc, /let session = syncMonitor\.sessionNumber\n/, '')));
check('self-test: a clear that does not raise the sign-in number is caught', J(null, null, null, mutate(vmAuth, /syncMonitor\.startNewSession\(\)\n/, '')));
check('self-test: recording the owner after the sign-in sync is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, mutate(vmMerge, /(\s*\/\/ Recorded[^\n]*\n)?(\s*if let userId = currentUser\?\.id \{ syncMonitor\.owner\.setOwner\(userId\) \}\n\s*syncMonitor\.owner\.clearDecisionOwed\(\)\n)(\s*await finishSignInSync\(\)\n)/, '$3$2'), vmAuth, storesSrc).length > 0);
check('self-test: an owed note that is never cleared is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, vmMerge.replace(/monitor\.owner\.clearDecisionOwed\(\)[^\n]*\n/, '').replace(/syncMonitor\.owner\.clearDecisionOwed\(\)\n/, ''), vmAuth, storesSrc).length > 0);
check('self-test: an old "question open" note left after a no-question decision is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, mutate(vmMerge, /monitor\.owner\.clearPendingAsk\(\)\n/, ''), vmAuth, storesSrc).length > 0);
check('self-test: a launch that ignores the owed note is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, vmMerge, mutate(vmAuth, /syncAfterSignIn\(interactive: syncMonitor\.owner\.decisionOwed\)/, 'syncAfterSignIn()'), storesSrc).length > 0);
check('self-test: a restore that starts the hold late is caught', judgeQueueFirstAndRestart(setlistsSrc, favouritesSrc, monitorSrc, vmMerge, mutate(vmAuth, /syncMonitor\.isDeciding = true\n\s*defer \{ syncMonitor\.isDeciding = false \}/, ''), storesSrc).length > 0);

/* ---------- 8: every request to the account that is followed by a write checks the sign-in number ---------- */
// The sites are FOUND from the source: any function in IHFeatures that awaits a call to the account (apiClient,
// sessionController, profileSync.sync) and afterwards writes to the device, queues, records a result or sends on.
const REQUEST_AT = /await\s+(?:[A-Za-z_.]*\.)?(?:apiClient|sessionController)\.\w+\(|await\s+profileSync\.sync\(/;
const WRITE_AFTER = /\b(?:currentUser|appStatus|favorites|setlists|captchaConfig|recentlyViewedSongs|sessionState)\s*=[^=]|offlineStore\.(?:upsert|replace|enqueue|dequeue|clear|delete|remove)\w*\(|recentlyViewedStore\.(?:remove|clear|record|add)\w*\(|setlistEditStampStore\.(?:forget|clearAll)\(|noteSync(?:Success|Failure)\(|syncMonitor\.(?:noteSuccess|noteFailure|owner|failure)|setlistSyncStateStore\.record\(|applyContentScope\(|resetLocalUserState\(/;
const SIGNIN_NUMBER_ALLOWED = {
    'AppRootViewModel+Auth.swift:signOut': 'the request ends the sign-in itself; clearing the device afterwards is the point',
    'AppRootViewModel+Auth.swift:deleteAccount': 'the request ends the account and its sign-in; clearing the device afterwards is the point',
    'AppRootViewModel+AccountDeletion.swift:deleteAccount': 'the request ends the account and its sign-in; clearing the device afterwards is the point',
    'AppRootViewModel+DeviceSignIn.swift:signOutEverywhere': 'the request ends this sign-in too; clearing the device afterwards is the point',
    'AppRootViewModel+Auth.swift:restoreSessionIfNeeded': 'runs once at launch and makes the sign-in itself; nothing is sent or replaced until it has decided (isDeciding)',
    'AppRootViewModel+SyncStatus.swift:pollSavingStatus': 'reads a setting of the whole site, the same for every person; it writes no personal data',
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
    if (sites.length < 15) p.push('found only ' + sites.length + ' request sites; the finder is broken');
    for (const s of sites) if (!s.checked && !allowed[s.key]) p.push(s.key + ' writes after a request to the account without checking the sign-in number');
    for (const key of Object.keys(allowed)) if (!sites.some((s) => s.key === key && !s.checked)) p.push('allow-list entry no longer needed or unknown: ' + key);
    return p;
}
const featureSources = files.filter((f) => /\/IHFeatures\/[^/]+\.swift$/.test(f)).map((f) => [f.split('/').pop(), strip(f)]);
check('Every request to the account that is followed by a write checks the sign-in number (or is listed with a reason)', judgeSignInNumber(featureSources, SIGNIN_NUMBER_ALLOWED).length === 0, judgeSignInNumber(featureSources, SIGNIN_NUMBER_ALLOWED).join('\n        '));
const mutateSource = (file, from, to) => featureSources.map(([n, c]) => (n === file ? [n, mutate(c, from, to)] : [n, c]));
check('self-test: a refresh of the current person without the check is caught', judgeSignInNumber(mutateSource('AppRootViewModel+Auth.swift', /guard session == syncMonitor\.sessionNumber else \{ return \}\n\s*currentUser = user/, 'currentUser = user'), SIGNIN_NUMBER_ALLOWED).length > 0);
check('self-test: a set-list send without the check is caught', judgeSignInNumber(featureSources.map(([n, c]) => (n === 'AppRootViewModel+Setlists.swift' ? [n, c.replace(/sessionNumber/g, 'sessionNumberX').replace(/sessionNumberX/g, 'other')] : [n, c])), SIGNIN_NUMBER_ALLOWED).length > 0);
check('self-test: a new function that writes after a request with no check is caught', judgeSignInNumber(featureSources.concat([['AppRootViewModel+New.swift', 'extension AppRootViewModel { func pull() async { let r = try? await apiClient.favorites()\n favorites = r ?? [] } }']]), SIGNIN_NUMBER_ALLOWED).length > 0);
check('self-test: an allow-list entry for a function that is checked is caught', judgeSignInNumber(featureSources, { ...SIGNIN_NUMBER_ALLOWED, 'AppRootViewModel+Favorites.swift:flushPendingFavoriteOps': 'x' }).length > 0);
check('self-test: removing a listed reason makes its site fail', judgeSignInNumber(featureSources, Object.fromEntries(Object.entries(SIGNIN_NUMBER_ALLOWED).filter(([k]) => !k.endsWith('pollSavingStatus')))).length > 0);

/* ---------- 9: a function that makes more than one request to the account checks the sign-in number between them ---------- */
// Found from the source. The requests are the ones that go to the account (apiClient, sessionController, the
// shared-settings run) plus the two helpers that are requests themselves (reading who is signed in). Two rules for any
// function with two or more of them: (1) the sign-in number is noted BEFORE the first one, and (2) it is checked in the
// text between each pair. Requests that are alternatives (separate `case` branches) are one request at a time.
const ANY_REQUEST = /await\s+(?:[A-Za-z_.]*\.)?(?:apiClient|sessionController)\.(?!installIdIfAvailable)\w+\(|await\s+profileSync\.sync\(|await\s+(?:self\.)?(?:resolveUnknownOwner|refreshCurrentUser|sendFavoriteAdds)\(/g;
const MULTI_REQUEST_ALLOWED = {
    'AppRootViewModel+Setlists.swift:refreshSetlistsFromServer': 'the two reads are alternatives (a plain read, or the first read that also brings back the account\'s clock reading): only one runs',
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
    if (sites.length < 8) p.push('found only ' + sites.length + ' multi-request functions; the finder is broken');
    for (const s of sites) for (const why of s.problems) if (!allowed[s.key]) p.push(s.key + ' ' + why);
    for (const key of Object.keys(allowed)) if (!sites.some((s) => s.key === key && s.problems.length > 0)) p.push('allow-list entry no longer needed or unknown: ' + key);
    return p;
}
check('Every function that makes several requests to the account notes the sign-in number first and checks it between them', judgeMultiRequest(featureSources, MULTI_REQUEST_ALLOWED).length === 0, judgeMultiRequest(featureSources, MULTI_REQUEST_ALLOWED).join('\n        '));
check('self-test: no check after reading who is signed in (heart add) is caught', judgeMultiRequest(mutateSource('AppRootViewModel+Favorites.swift', /(await resolveUnknownOwner\(\)\n)\s*guard session == syncMonitor\.sessionNumber else \{ return \}\n(\s*guard !sendsAreHeld else \{\n\s*await refreshSyncStatus\(\)\n\s*return\n\s*\}\n\s*do \{\n\s*let saved = try await sendFavoriteAdds)/, '$1$2'), MULTI_REQUEST_ALLOWED).length > 0);
check('self-test: no check after reading who is signed in (set-list send) is caught', judgeMultiRequest(mutateSource('AppRootViewModel+SetlistSend.swift', /(await resolveUnknownOwner\(\)\n)\s*guard session == syncMonitor\.sessionNumber else \{ return false \}\n/, '$1'), MULTI_REQUEST_ALLOWED).length > 0);
check('self-test: noting the sign-in number after the first request is caught', judgeMultiRequest(mutateSource('AppRootViewModel+Favorites.swift', /(private func removeFavoriteOptimistically\(_ songId: SongID\) async \{\n)[^\n]*\n\s*let session = syncMonitor\.sessionNumber\n/, '$1'), MULTI_REQUEST_ALLOWED).length > 0);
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
    if (!/signedInAs:\s*startedWith/.test(get) || !/let startedWith = started \?\? currentSignIn\(\)/.test(get)) p.push('a retried read does not keep the sign-in it started with');
    if (!/signedInAs:\s*signedInAs/.test(endpoints)) p.push('the settings endpoints do not pass the sign-in on');
    // (`funcBody` stops at the first `)`, which here is inside the closure parameter, so slice from the declaration instead.)
    const sync = coord.slice(coord.indexOf('func sync('), coord.indexOf('func schedule('));
    if (!/currentSignIn\(\)/.test(sync) || !/profileSyncRead\(cursor: cursor, signedInAs: signIn\)/.test(sync) || !/profileSyncSend\(request, signedInAs: signIn\)/.test(sync)) p.push('a settings run does not use the sign-in it started with for every request');
    if (!/guard stillCurrent\(\)/.test(sync)) p.push('the coordinator records an outcome for a person who is no longer signed in');
    const run = funcBody(engine, 'sync');
    if (!/ensureCurrent\(transport\)/.test(run) || !/if await transport\.isCurrent\(\) \{ stateStore\.save\(state, userId: userId\) \} else \{ return \.failed \}/.test(run)) p.push('the settings run does not stop or skip saving after the sign-in changed');
    const pull = funcBody(engine, 'pull');
    if (!/ensureCurrent\(transport\)[\s\S]*transport\.read\(from\)[\s\S]*ensureCurrent\(transport\)/.test(pull)) p.push('the read loop does not check the sign-in around each read');
    const push = funcBody(engine, 'push');
    if (!/ensureCurrent\(transport\)[\s\S]*transport\.send\(request\)[\s\S]*ensureCurrent\(transport\)/.test(push)) p.push('the send loop does not check the sign-in around each send');
    return p;
}
check('Requests are tied to the sign-in they started with', judgeTied(apiClientSrc, netSrc, engineSrc, coordSrc, endpointSrc).length === 0, judgeTied(apiClientSrc, netSrc, engineSrc, coordSrc, endpointSrc).join('\n        '));
check('self-test: a precondition in the client is caught', judgeTied(apiClientSrc + '\nfunc x() { precondition(true, "x") }', netSrc, engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a retry that uses the current sign-in is caught', judgeTied(apiClientSrc, mutate(netSrc, /signedInAs:\s*startedWith/, 'signedInAs: nil'), engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a request that does not refuse a changed sign-in is caught', judgeTied(apiClientSrc, mutate(netSrc, /expected\.token != bearerToken/, 'false'), engineSrc, coordSrc, endpointSrc).length > 0);
check('self-test: a settings send without the sign-in is caught', judgeTied(apiClientSrc, netSrc, engineSrc, mutate(coordSrc, /profileSyncSend\(request, signedInAs: signIn\)/, 'profileSyncSend(request)'), endpointSrc).length > 0);
check('self-test: no check around a send is caught', judgeTied(apiClientSrc, netSrc, mutate(engineSrc, /(reply = try await transport\.send\(request\)\n)\s*try await ensureCurrent\(transport\)\n/, '$1'), coordSrc, endpointSrc).length > 0);
check('self-test: saving the notebook after sign-out is caught', judgeTied(apiClientSrc, netSrc, mutate(engineSrc, /if await transport\.isCurrent\(\) \{ stateStore\.save\(state, userId: userId\) \} else \{ return \.failed \}/, 'stateStore.save(state, userId: userId)'), coordSrc, endpointSrc).length > 0);

/* ---------- 11: waiting changes follow the account that made them; reads and sends are only counted when the account took them ---------- */
const sendSrc = strip(find('AppRootViewModel+SetlistSend.swift'));
const favDecodeSrc = strip(find('FavoritesDecoding.swift'));
function judgeAccountRules(favs, merge, auth, setlists, send, decode) {
    const p = [];
    // (1) items and changes left from another account are set aside and cleared, with every step checked, before the question is decided
    const decide = funcBody(merge, 'decideAfterSignIn');
    const dropAt = decide.search(/owner != userId, !\(await setAsideItemsOfAnotherAccount\(\)\) \{/);
    const askAt = decide.search(/MergeAskRules\.mustAsk\(/);
    if (dropAt < 0 || askAt < 0 || dropAt > askAt) p.push('items and waiting changes from another account are not set aside before the sign-in is decided');
    const failAt = decide.search(/setAsideItemsOfAnotherAccount\(\)\) \{[\s\S]{0,260}return\s*\}/);
    if (failAt < 0 || !/setOwnerUnknown\(true/.test(decide.slice(dropAt, dropAt + 300))) p.push('a failed set-aside does not keep everything held');
    const drop = funcBody(merge, 'setAsideItemsOfAnotherAccount');
    const clears = ['clearAllPendingSetlistOps', 'clearPendingFavoriteOps', 'clearSetlists', 'clearFavorites'];
    if (clears.some((c) => !new RegExp('try await offlineStore\\.' + c + '\\(\\)').test(drop)) || /try\?\s*await offlineStore\.clear/.test(drop)) p.push('the set-aside does not clear both queues and both saved lists with every error checked');
    const boxAt = drop.search(/setAside\.add\(/);
    const firstClearAt = drop.search(/offlineStore\.clear/);
    if (boxAt < 0 || firstClearAt < 0 || boxAt > firstClearAt || !/allFavorites\(\)/.test(drop) || !/allSetlists\(\)/.test(drop)) p.push('the other account\'s saved items are not put in the safe-keeping box before they are removed');
    const unknownBranch = decide.slice(decide.indexOf('} else if'));
    if (!/deviceHoldsItemsOrWaitingChanges\(\)/.test(unknownBranch)) p.push('an unreadable profile does not hold when only waiting changes remain');
    const holds = funcBody(merge, 'deviceHoldsItemsOrWaitingChanges');
    if (!/pendingFavoriteOps\(\)/.test(holds) || !/pendingSetlistOps\(\)/.test(holds) || !/else \{ return true \}/.test(holds)) p.push('the held check ignores the waiting queues or treats an unreadable queue as empty');
    // (2) a device that holds an account's favourites shows none of them while signed out
    const load = funcBody(favs, 'loadFavoritesIfNeeded');
    const loadFull = favs.slice(favs.indexOf('func loadFavoritesIfNeeded(includingAccountData'));
    if (!/includingAccountData/.test(loadFull) || !/owner\.ownerId != nil/.test(loadFull) || !/isSignedInNow\(\)/.test(loadFull.slice(0, 600))) p.push('the favourites read does not hide an account\'s favourites while signed out');
    if (!/restoreSessionIfNeeded/.test(auth) || !/!sessionState\.isSignedIn,\s*syncMonitor\.owner\.ownerId != nil/.test(funcBody(auth, 'restoreSessionIfNeeded'))) p.push('a rejected saved sign-in does not clear the favourites shown');
    if (!/loadFavoritesIfNeeded\(includingAccountData:\s*true\)/.test(funcBody(auth, 'resetLocalUserState'))) p.push('sign-out does not read the favourites in full before setting them aside');
    // (3) the first read after signing in records the account's clock reading
    const refresh = funcBody(setlists, 'refreshSetlistsFromServer');
    if (!/syncSetlists\(\[\],\s*mode:\s*\.merge/.test(refresh) || !/setlistSyncStateStore\.record\(readingToKeep/.test(refresh)) p.push('the first read after signing in does not record the account\'s clock reading');
    // (4) a list edited here and deleted elsewhere is kept as a new list
    const absorb = send.slice(send.indexOf('func absorbSetlistSyncResult'), send.indexOf('static func recoveryCopyId'));
    if (!/editedIds\.contains\(tombstone\.id\)/.test(absorb) || !/recoveryCopyId\(for:/.test(absorb)) p.push('an edited list deleted elsewhere is dropped');
    // its copy is stored and queued before the original is removed or replaced, whether or not another change landed
    const copyAt = absorb.search(/offlineStore\.upsertSetlist\(copy\)/);
    const queueCopyAt = absorb.search(/enqueuePendingSetlistOp\(PendingSetlistOp\(setlistId: copy\.id/);
    const replaceAt = absorb.search(/replaceSetlists\(/);
    const removeAt = absorb.search(/deleteSetlistLocally\(/);
    const gateAt = absorb.search(/if canReplace/);
    if (copyAt < 0 || queueCopyAt < 0 || gateAt < 0 || copyAt > gateAt || queueCopyAt > gateAt || copyAt > replaceAt || copyAt > removeAt) p.push('the kept copy is not stored and queued before the original is removed');
    if (!/catch \{ continue \}/.test(absorb) || !/keptOriginals/.test(absorb)) p.push('an edited list whose copy could not be stored is not left in place');
    if (!/dequeuePendingSetlistOp\(setlistId: id\)[\s\S]{0,80}setlistEditStampStore\.forget\(id\)/.test(absorb) || !/!reportedDeleted\.contains/.test(send)) p.push('the edit note of a list reported deleted is forgotten before its copy is stored');
    if (!/func recoveryCopyId[^}]*"-kept"/.test(send)) p.push('the kept copy has no id derived from the original (a repeat would make a second copy)');
    // (6) a first send reads the account first and quotes its reading
    const sendOnce = funcBody(send, 'sendSetlistsOnce');
    const readAt = sendOnce.search(/readAccountBeforeFirstSend\(/);
    const syncAt = sendOnce.search(/apiClient\.syncSetlists\(sent/);
    if (readAt < 0 || syncAt < 0 || readAt > syncAt || !/since == nil/.test(sendOnce)) p.push('a send without the account\'s clock reading is possible');
    // (5) a request finishing after a newer change to the same song sends the latest state again
    const resends = (favs.match(/await resendFavoriteIfSuperseded\(/g) || []).length;
    if (resends < 4) p.push('only ' + resends + ' send paths re-send a superseded favourite');
    // (6) + (7) additions go through the one helper: groups of at most the limit, read-only answers are not a save
    if (/apiClient\.favoritesSync\(/.test(favs + merge)) p.push('a favourites send does not go through the grouped helper');
    const helper = funcBody(favs, 'sendFavoriteAdds');
    if (!/FavoritesSyncOutcome\.requestLimit/.test(helper) || !/min\(start \+ limit/.test(helper)) p.push('favourites are not sent in groups of at most the limit');
    const roAt = helper.search(/outcome\.readOnly/);
    const savedAt = helper.search(/await onSaved\(/);
    if (roAt < 0 || savedAt < 0 || roAt > savedAt || !/notePaused\(\)/.test(helper)) p.push('a read-only answer is treated as saved');
    if (!/truncated/.test(helper)) p.push('a truncated answer is treated as fully saved');
    // the sign-in is checked before every group; only favourites the account returned are counted as saved
    const reqAt = helper.search(/favoritesSyncOutcome\(/);
    const guardAt = helper.search(/guard session == syncMonitor\.sessionNumber, !sendsAreHeld else \{ return false \}/);
    if (reqAt < 0 || guardAt < 0 || guardAt > reqAt) p.push('the sign-in is not checked before each group is sent');
    if (!/returned\.contains\(\$0\.songId\)/.test(helper) || !/outcome\.favorites/.test(helper)) p.push('an entry the account did not return is counted as saved');
    if (!/counters/.test(helper) || !/resendFavoriteIfSuperseded\(/.test(helper)) p.push('a bulk add does not leave out or re-send a song changed meanwhile');
    if (!/sendFavoriteAdds\(toSend, session: session, counters: counters\)/.test(funcBody(merge, 'addDeviceItemsToAccount'))) p.push('"Add to My Account" does not pass the change numbers noted before queueing');
    if ((favs.match(/taken\.contains\(where: \{ \$0\.songId == songId \}\)/g) || []).length < 2) p.push('a single send removes the queued entry without checking the account returned it');
    if (!/readOnly: envelope\.readOnly \?\? false/.test(decode.replace(/\s+/g, ' ').replace(/readOnly:\s*envelope\.readOnly \?\? false/, 'readOnly: envelope.readOnly ?? false')) || !/truncated: envelope\.truncated \?\? false/.test(decode.replace(/\s+/g, ' '))) p.push('the reply flags are not read');
    if (!/sendFavoriteAdds\(toSend/.test(funcBody(merge, 'addDeviceItemsToAccount'))) p.push('"Add to My Account" does not send in groups');
    // (8) "Keep Only on This Device": ownership is assigned only after the clears worked
    const keep = funcBody(merge, 'keepDeviceItemsOnDevice');
    const catchAt = keep.search(/\}\s*catch\s*\{/);
    const ownerAt = keep.search(/owner\.setOwner\(/);
    const finishAt = keep.search(/finishSignInSync\(\)/);
    if (catchAt < 0 || !/return/.test(keep.slice(catchAt, catchAt + 200)) || ownerAt < catchAt || finishAt < catchAt) p.push('"Keep Only on This Device" assigns ownership or sends even when clearing failed');
    if (/try\?\s*await offlineStore\.clear/.test(keep)) p.push('"Keep Only on This Device" ignores a failed clear');
    if (!/clearPendingFavoriteOps\(\)/.test(keep)) p.push('"Keep Only on This Device" leaves waiting favourites queued');
    void load;
    return p;
}
const jar = (o = {}) => judgeAccountRules(o.favs || favouritesSrc, o.merge || vmMerge, o.auth || vmAuth, o.setlists || setlistsSrc, o.send || sendSrc, o.decode || favDecodeSrc);
check('Waiting changes follow their account; read-only and over-limit answers are not counted as saved', jar().length === 0, jar().join('\n        '));
check('self-test: not setting aside another account\'s items is caught', jar({ merge: mutate(vmMerge, /, !\(await setAsideItemsOfAnotherAccount\(\)\)/, ', false') }).length > 0);
check('self-test: dropping only one queue is caught', jar({ merge: mutate(vmMerge, /\s*try await offlineStore\.clearAllPendingSetlistOps\(\)\n(\s*try await offlineStore\.clearPendingFavoriteOps\(\)\n\s*try await offlineStore\.clearSetlists\(\)\n\s*try await offlineStore\.clearFavorites\(\)\n\s*\} catch \{ return false \}\n\s*setlistEditStampStore)/, '\n$1') }).length > 0);
check('self-test: ignoring a failed clear of another account\'s items is caught', jar({ merge: mutate(vmMerge, /try await offlineStore\.clearAllPendingSetlistOps\(\)\n(\s*try await offlineStore\.clearPendingFavoriteOps)/, 'try? await offlineStore.clearAllPendingSetlistOps()\n$1') }).length > 0);
check('self-test: carrying on after a failed set-aside is caught', jar({ merge: mutate(vmMerge, /await noteSyncFailure\(APIErrorPlaceholder\.setAsideFailed\)\n\s*return\n(\s*\}\n\s*let monitor)/, 'await noteSyncFailure(APIErrorPlaceholder.setAsideFailed)\n$1') }).length > 0);
check('self-test: removing before the safe-keeping box is written is caught', jar({ merge: mutate(vmMerge, /if !items\.isEmpty, !syncMonitor\.setAside\.add\(items\) \{ return false \}/, '') }).length > 0);
check('self-test: an unreadable profile that ignores waiting changes is caught', jar({ merge: mutate(vmMerge, /\} else if await deviceHoldsItemsOrWaitingChanges\(\) \{/, '} else if !favorites.isEmpty || !setlists.isEmpty {') }).length > 0);
check('self-test: treating an unreadable queue as empty is caught', jar({ merge: mutate(vmMerge, /\n\s*else \{ return true \}/, '\n else { return false }') }).length > 0);
check('self-test: not checking the sign-in before each group is caught', jar({ favs: mutate(favouritesSrc, /guard session == syncMonitor\.sessionNumber, !sendsAreHeld else \{ return false \}/, 'guard !sendsAreHeld else { return false }') }).length > 0);
check('self-test: counting every sent favourite as saved is caught', jar({ favs: mutate(favouritesSrc, /let taken = group\.filter \{ returned\.contains\(\$0\.songId\) \}/, 'let taken = group') }).length > 0);
check('self-test: a bulk add that does not re-send a changed song is caught', jar({ favs: mutate(favouritesSrc, /await resendFavoriteIfSuperseded\(favourite\.songId, sentAt: counters\[favourite\.songId\], session: session\)/, '') }).length > 0);
check('self-test: a bulk add that does not pass the change numbers is caught', jar({ merge: mutate(vmMerge, /, counters: counters\)/, ')') }).length > 0);
check('self-test: a single send that removes the entry whatever the account returned is caught', jar({ favs: favouritesSrc.replace(/if taken\.contains\(where: \{ \$0\.songId == songId \}\), /g, 'if ') }).length > 0);
check('self-test: removing the original before its copy is stored is caught', jar({ send: mutate(sendSrc, /(var recovered: \[Setlist\] = \[\])/, 'try? await offlineStore.replaceSetlists(with: result.setlists)\n$1') }).length > 0);
check('self-test: forgetting the note of a list reported deleted too early is caught', jar({ send: mutate(sendSrc, /ids\.filter \{ !reportedDeleted\.contains\(\$0\) \}/, 'ids') }).length > 0);
check('self-test: a random id for the kept copy is caught', jar({ send: mutate(sendSrc, /id \+ "-kept"/, 'Setlist.makeId()') }).length > 0);
check('self-test: sending without the account\'s clock reading is caught', jar({ send: mutate(sendSrc, /if since == nil, let userId \{/, 'if false, let userId {') }).length > 0);
check('self-test: showing an account\'s favourites while signed out is caught', jar({ favs: mutate(favouritesSrc, /syncMonitor\.owner\.ownerId != nil, /, '') }).length > 0);
check('self-test: a rejected saved sign-in that keeps the favourites is caught', jar({ auth: mutate(vmAuth, /if !sessionState\.isSignedIn, syncMonitor\.owner\.ownerId != nil \{/, 'if false {') }).length > 0);
check('self-test: not recording the clock reading is caught', jar({ setlists: mutate(setlistsSrc, /setlistSyncStateStore\.record\(readingToKeep, forUser: userId\)/, 'noop()') }).length > 0);
check('self-test: dropping an edited list deleted elsewhere is caught', jar({ send: mutate(sendSrc, /where editedIds\.contains\(tombstone\.id\)/, 'where false') }).length > 0);
check('self-test: no re-send after a superseded request is caught', jar({ favs: favouritesSrc.replace(/await resendFavoriteIfSuperseded\(songId, sentAt: seq, session: session\)/, '') }).length > 0);
check('self-test: sending all favourites in one request is caught', jar({ favs: mutate(favouritesSrc, /min\(start \+ limit, items\.count\)/, 'items.count') }).length > 0);
check('self-test: treating a read-only answer as saved is caught', jar({ favs: mutate(favouritesSrc, /if outcome\.readOnly \{/, 'if false {') }).length > 0);
check('self-test: a direct favourites send is caught', jar({ merge: vmMerge + '\nfunc x() async { _ = try? await apiClient.favoritesSync(mode: .merge, favorites: []) }' }).length > 0);
check('self-test: ignoring a failed clear in "Keep Only on This Device" is caught', jar({ merge: mutate(vmMerge, /try await offlineStore\.clearFavorites\(\)/, 'try? await offlineStore.clearFavorites()') }).length > 0);
check('self-test: assigning ownership before the clears is caught', jar({ merge: mutate(vmMerge, /(private func keepDeviceItemsOnDevice[^{]*\{)/, '$1 syncMonitor.owner.setOwner(question.userId)') }).length > 0);
check('self-test: leaving waiting favourites queued when keeping on the device is caught', jar({ merge: mutate(vmMerge, /\s*try await offlineStore\.clearPendingFavoriteOps\(\)\n(\s*try await offlineStore\.clearSetlists)/, '\n$1') }).length > 0);

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
