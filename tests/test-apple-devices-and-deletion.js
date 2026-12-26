/**
 * tests/test-apple-devices-and-deletion.js - the Apple devices list, history controls and 30-day account deletion keep
 * their promises (accounts phase A7, #2300; rules #35, #54, #55, #56, #60; decisions D-035, D-049)
 *
 * ELI5
 * ----
 * A person can now see their signed-in devices, sign one out, remove songs from their history and delete their account
 * now or in 30 days. The easy mistakes: signing this device out without asking about changes not yet sent; asking a
 * server that does not know the 30-day choice to use it; hiding the date; matching the server's sentence instead of its
 * status and reason word; a button with no spoken label. This guard reads the Swift source and checks all of that, then
 * breaks copies of the source to prove each check can fail.
 *
 * Detailed (rules #34, #35, #54)
 * ------------------------------
 * Screens are FOUND from the tree (the app files that call `loadDevices(`, `loadViewingHistory(` or
 * `deleteAccount(proof:`); comments are stripped first.
 *   1. Devices: this device and "Sign Out Everywhere" go through `signOut(discardUnsent:` and
 *      `signOutEverywhere(discardUnsent:` (which ask about unsent changes); the screen catches
 *      `SignOutBlockedByUnsentChanges`, passes `discardUnsent: true` only from the explicit "anyway" choice, and never
 *      reaches the session controller; another device never touches this sign-in.
 *   2. Deletion: `when` is written only for the 30-day choice; the picker is drawn only where the site offers it
 *      (`app_status.accountDeletion`); unsent changes are asked about before the server, local data cleared after.
 *   3. Words: UTC due date with its label, cancel-by-signing-in, write-it-down, welcome-back (both hand sign-ins).
 *   4. Refusals: by status plus reason word (409 `recent_account_help`), same word as the website; no server sentence.
 *   5. History: the account is asked first; clearing asks first.
 *   6. Controls: hints/labels, no fixed font sizes or one-line limits; platform gates.
 *   7. Self-tests: every rule is run on a broken copy and must report a problem.
 *
 * Usage: node tests/test-apple-devices-and-deletion.js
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

const files = appSwiftFiles();
const strip = (rel) => stripSwift(read(rel));
const mutate = (src, from, to) => { const out = src.replace(from, to); if (out === src) throw new Error('self-test mutation changed nothing: ' + from); return out; };
const find = (name) => { const f = files.find((x) => x.endsWith('/' + name)); if (!f) throw new Error('missing ' + name); return f; };
const findCalling = (re) => files.filter((f) => re.test(strip(f)));
function funcBody(code, name) {
    const at = code.search(new RegExp('func\\s+' + name + '\\s*[<(]'));
    if (at < 0) return '';
    const open = code.indexOf('{', code.indexOf(')', at));
    const blk = open < 0 ? null : braceBlock(code, open);
    return blk ? blk.text : '';
}
const verdict = (name, problems) => check(name, problems.length === 0, problems.join('\n        '));

const deviceFiles = findCalling(/\bloadDevices\(/).filter((f) => f.endsWith('DevicesView.swift'));
const historyFiles = findCalling(/\bloadViewingHistory\(/).filter((f) => f.endsWith('ViewingHistoryView.swift'));
const deleteFiles = findCalling(/\bdeleteAccount\(proof:/).filter((f) => f.endsWith('AccountDeleteView.swift'));
check('found the devices, history and deletion screens from the tree', deviceFiles.length === 1 && historyFiles.length === 1 && deleteFiles.length === 1);

const devices = strip(deviceFiles[0]);
const history = strip(historyFiles[0]);
const deleteView = strip(deleteFiles[0]);
const rules = strip(find('AccountDeletionRules.swift'));
const devRules = strip(find('AccountDevicesRules.swift'));
const timestamp = strip(find('ServerTimestamp.swift'));
const vmDelete = strip(find('AppRootViewModel+AccountDeletion.swift'));
const vmDevices = strip(find('AppRootViewModel+Devices.swift'));
const vmHistory = strip(find('AppRootViewModel+HistoryControls.swift'));
const vmAuth = strip(find('AppRootViewModel+Auth.swift'));
const root = strip(find('RootContainerView.swift'));
const notice = strip(find('DeletionCancelledNotice.swift'));
const accountView = strip(find('AccountView.swift'));
const pauseRow = strip(find('HistoryPauseRow.swift'));
const endpoints = strip(find('AccountEndpoints.swift'));
const reasonSrc = strip(find('AccountReason.swift'));
const session = strip(find('SessionController.swift'));
const webConst = fs.readFileSync(path.join(REPO, 'appWeb/public_html/js/constants.js'), 'utf8').match(/ACCOUNT_DELETE_RECENT_HELP_REASON = '([a-z_]+)'/);

/* ---------- 1: devices ---------- */
function judgeDevices(code, vmDev) {
    const p = [];
    if (!/\.signOut\(discardUnsent:/.test(code)) p.push('this device is not signed out through signOut(discardUnsent:)');
    if (!/\.signOutEverywhere\(discardUnsent:/.test(code)) p.push('sign out everywhere does not go through signOutEverywhere(discardUnsent:)');
    if (!/SignOutBlockedByUnsentChanges/.test(code)) p.push('SignOutBlockedByUnsentChanges is not caught');
    for (const w of ['Try Again', 'Sign Out Anyway', 'Cancel']) if (!new RegExp('"' + w + '"', 'i').test(code)) p.push('the unsent question has no "' + w + '"');
    const literal = (code.match(/discardUnsent:\s*true/g) || []).length;
    if (literal !== 1) p.push('discardUnsent: true appears ' + literal + ' times (want exactly one, the explicit "anyway")');
    if (/sessionController|tokenStore|Keychain/.test(code)) p.push('the screen reaches the session controller, token or Keychain');
    if (!/signOutOtherDevice\(/.test(code)) p.push('another device is not signed out through signOutOtherDevice');
    if (/sessionController|signOut\(|signOutEverywhere\(/.test(vmDev.replace(/func signOutOtherDevice/, ''))) p.push('the devices view model touches this sign-in');
    return p;
}
verdict('Devices: this device and sign out everywhere ask about unsent changes; another device never touches this sign-in', judgeDevices(devices, vmDevices));

/* ---------- 2: `when` only when offered; unsent first ---------- */
function judgeWhen(view, ep, rl, vm) {
    const p = [];
    if (!/when == \.grace \? when\.rawValue : nil/.test(ep)) p.push('the endpoint does not leave `when` out unless it is the 30-day choice');
    if (!/\.deleteAccount\(proof:\s*\w+,\s*when:/.test(view)) p.push('the screen does not pass the chosen `when`');
    const at = view.search(/Picker\(/);
    const gate = at < 0 ? -1 : view.lastIndexOf('if offersThirtyDay', at);
    if (at < 0 || gate < 0 || view.slice(gate, at).includes('} else') || view.slice(gate, at).length > 600) p.push('the 30-day picker is not inside `if offersThirtyDay`');
    if (!/accountDeletion\s*==\s*true/.test(rl)) p.push('offersThirtyDay does not read app_status.accountDeletion');
    if (!/AccountDeletionRules\.offersThirtyDay\(appStatus\)/.test(vm)) p.push('the view model does not use the rule');
    const body = funcBody(vm, 'deleteAccount');
    const a = body.indexOf('ensureNothingUnsent('), b = body.indexOf('sessionController.deleteAccount('), c = body.indexOf('resetLocalUserState()');
    if (!(a >= 0 && b > a && c > b)) p.push('deleteAccount must ask about unsent changes, then the server, then clear this device');
    if (!/SignOutBlockedByUnsentChanges/.test(view)) p.push('the deletion screen does not catch the unsent-changes question');
    if (!/Delete Anyway/.test(view)) p.push('the deletion unsent question lacks "Delete Anyway"');
    return p;
}
verdict('Deletion: `when` only for the 30-day choice and only where offered; unsent changes asked first', judgeWhen(deleteView, endpoints, rules, vmDelete));

/* ---------- 3: words ---------- */
function judgeWords(rl, ts, view, auth, rootCode, noticeCode, sess) {
    const p = [];
    if (!/\(UTC\)/.test(ts)) p.push('the date has no "(UTC)" label');
    if (!/Sign in before then to cancel\./.test(rl)) p.push('"Sign in before then to cancel" is missing');
    if (!/Write this date down\./.test(rl)) p.push('"Write this date down" is missing');
    if (!/We will email you a reminder/.test(rl)) p.push('the reminder sentence is missing');
    if (!/scheduledMessage\(dueAt:/.test(view)) p.push('the success screen does not state the due date');
    if (!/Welcome back/.test(rl)) p.push('the welcome-back message is missing');
    const n = (auth.match(/noteWelcomeBackIfDeletionCancelled\(\)/g) || []).length;
    if (n !== 2) p.push('both hand sign-ins must show the welcome-back message (found ' + n + ')');
    if (!/signInCancelledDeletion\s*=\s*session\.deletionCancelled/.test(sess)) p.push('deletion_cancelled is not carried from the sign-in answer');
    if (!/deletionCancelledNotice\(/.test(rootCode)) p.push('the welcome-back alert is not attached at the root');
    if (!/\.alert\(/.test(noticeCode)) p.push('the welcome-back message is not an alert');
    return p;
}
verdict('Words: UTC due date, cancel-by-signing-in, write-it-down and the welcome-back message are present and wired', judgeWords(rules, timestamp, deleteView, vmAuth, root, notice, session));

/* ---------- 4: refusals ---------- */
function judgeRefusals(rl, view, dr, reason) {
    const p = [];
    if (!/case 409:[\s\S]*?\.recentAccountHelp/.test(rl)) p.push('recent_account_help is not a reason inside the 409 status case');
    if (!/graceOffered/.test(rl)) p.push('graceOffered is not honoured in the wording');
    if (!/AccountRefusal\(/.test(view)) p.push('the screen does not decide from AccountRefusal');
    if (!/matches\(409,\s*\.recentAccountHelp\)/.test(view)) p.push('the 7-day hold does not move the person to the 30-day choice');
    for (const code of [rl, view, dr]) if (/\.localizedDescription/.test(code)) p.push('a server sentence is shown');
    if (!webConst || !new RegExp('case recentAccountHelp = "' + webConst[1] + '"').test(reason)) p.push('the reason word differs from the website\'s');
    return p;
}
verdict('Refusals: status plus reason word, 409 recent_account_help handled, no server sentence', judgeRefusals(rules, deleteView, devRules, reasonSrc));

/* ---------- 5: history ---------- */
function judgeHistory(vm, view) {
    const p = [];
    for (const [fn, call, after] of [['removeFromHistory', 'songHistoryRemove(', 'recentlyViewedStore.remove('], ['clearViewingHistory', 'songHistoryClear(', 'recentlyViewedStore.clear(']]) {
        const body = funcBody(vm, fn);
        const a = body.indexOf(call), b = body.indexOf(after);
        if (!(a >= 0 && b > a)) p.push(fn + ' must ask the account first and change this device afterwards');
    }
    if (!/confirmationDialog\(/.test(view)) p.push('clearing does not ask first');
    if (!/AccountRefusal\(/.test(vm)) p.push('history failures are not read from AccountRefusal');
    if (!/Manage Viewing History/.test(pauseRow)) p.push('Settings has no way into the history screen');
    return p;
}
verdict('History: the account is asked first; clearing asks first', judgeHistory(vmHistory, history));

/* ---------- 6: controls and gates ---------- */
/** Offsets covered by system dialogs (alert / confirmationDialog), whose buttons the system reads out itself. */
function dialogRanges(code) {
    const out = [];
    for (const name of ['.confirmationDialog', '.alert']) {
        for (const call of callArguments(code, name)) {
            let i = code.indexOf('(', call.index) + 1 + call.args.length + 1;
            for (let n = 0; n < 2; n++) {
                const open = code.indexOf('{', i);
                if (open < 0 || code.slice(i, open).replace(/message:|\s/g, '') !== '') break;
                const blk = braceBlock(code, open);
                if (!blk) break;
                out.push([blk.start, blk.end]);
                i = blk.end + 1;
            }
        }
    }
    return out;
}
function judgeControls(pairs) {
    const p = [];
    for (const [f, code] of pairs) {
        const ranges = dialogRanges(code);
        const re = /\b(Button|Toggle|Picker)\(/g;
        let m;
        while ((m = re.exec(code)) !== null) {
            if (ranges.some(([a, b]) => m.index > a && m.index < b)) continue;
            const line = code.slice(m.index, code.indexOf('\n', m.index));
            if (/role:\s*\.cancel|Button\("(Done|Cancel)"/.test(line)) continue;
            const near = code.slice(m.index).split('\n').slice(0, 24).join('\n');
            if (!/\.accessibilityHint\(|\.accessibilityLabel\(/.test(near)) p.push(f + ': no hint or label: ' + line.trim().slice(0, 50));
        }
        if (/\.font\(\.system\(size:/.test(code)) p.push(f + ': a fixed font size');
        if (/\.lineLimit\(1\)/.test(code)) p.push(f + ': a one-line limit');
    }
    return p;
}
const screens = [['DevicesView', devices], ['ViewingHistoryView', history], ['AccountDeleteView', deleteView], ['HistoryPauseRow', pauseRow]];
verdict('Controls: every button has a hint or label; Larger Text is not blocked', judgeControls(screens));

const gate = /#if os\(iOS\) \|\| os\(macOS\) \|\| os\(visionOS\)/;
function judgeGates(dev, hist, acct, pause) {
    const p = [];
    if (!gate.test(dev)) p.push('the devices screen is not behind the iPhone/iPad/Mac/Vision gate');
    if (!gate.test(hist)) p.push('the history screen is not behind the gate');
    const e = acct.indexOf('isPresentingDevices = true');
    if (e < 0) p.push('Account has no way into devices');
    else if (acct.slice(0, e).lastIndexOf('#if os(iOS) || os(macOS) || os(visionOS)') < acct.slice(0, e).lastIndexOf('#endif')) p.push('the Account entry to devices is outside the gate');
    if (!gate.test(pause)) p.push('the Settings entry to history is not gated');
    return p;
}
verdict('Gates: the new screens and ways into them are limited to iPhone, iPad, Mac and Vision', judgeGates(devices, history, accountView, pauseRow));

/* ---------- 7: self-tests ---------- */
const broken = (name, ps) => check('self-test: ' + name, ps.length > 0);
broken('a literal discardUnsent: true is caught', judgeDevices(devices + '\nx.signOut(discardUnsent: true)', vmDevices));
broken('sessionController reached from the screen is caught', judgeDevices(devices + '\nrootViewModel.sessionController', vmDevices));
broken('missing unsent catch is caught', judgeDevices(devices.replace(/SignOutBlockedByUnsentChanges/g, 'Other'), vmDevices));
broken('`when` always sent is caught', judgeWhen(deleteView, mutate(endpoints, /when == \.grace \? when\.rawValue : nil/, 'when.rawValue'), rules, vmDelete));
broken('offer read from something else is caught', judgeWhen(deleteView, endpoints, mutate(rules, /accountDeletion\s*==\s*true/, 'x == true'), vmDelete));
broken('deleting before the unsent question is caught', judgeWhen(deleteView, endpoints, rules, mutate(vmDelete, /ensureNothingUnsent\(/, 'noop(')));
broken('a missing UTC label is caught', judgeWords(rules, timestamp.replace(/\(UTC\)/g, ''), deleteView, vmAuth, root, notice, session));
broken('a missing cancel sentence is caught', judgeWords(mutate(rules, /Sign in before then to cancel\./g, 'Bye.'), timestamp, deleteView, vmAuth, root, notice, session));
broken('a sign-in without welcome-back is caught', judgeWords(rules, timestamp, deleteView, mutate(vmAuth, /await noteWelcomeBackIfDeletionCancelled\(\)/, ''), root, notice, session));
broken('an unattached welcome-back alert is caught', judgeWords(rules, timestamp, deleteView, vmAuth, root.replace(/deletionCancelledNotice\(/g, 'zzz('), notice, session));
broken('the 7-day hold outside 409 is caught', judgeRefusals(mutate(rules, /case 409:/, 'case 410:'), deleteView, devRules, reasonSrc));
broken('a server sentence is caught', judgeRefusals(rules, deleteView + '\nText(e.localizedDescription)', devRules, reasonSrc));
broken('a different reason word is caught', judgeRefusals(rules, deleteView, devRules, reasonSrc.replace('recent_account_help', 'recent_help')));
broken('local change before the account answers is caught', judgeHistory(vmHistory.replace(/songHistoryRemove\(/g, 'zzz('), history));
broken('clearing without asking is caught', judgeHistory(vmHistory, history.replace(/confirmationDialog\(/g, 'zzz(')));
broken('a button with no hint is caught', judgeControls([['x', 'Button("Go") { }\nText("y")']]));
broken('a fixed font size is caught', judgeControls([['x', 'Text("a").font(.system(size: 12))']]));
broken('an ungated screen is caught', judgeGates(devices.replace(gate, '#if true'), history, accountView, pauseRow));

if (failures > 0) { console.log('\n' + failures + ' check(s) FAILED'); process.exit(1); }
console.log('\nAll checks passed.');
