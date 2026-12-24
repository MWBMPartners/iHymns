/**
 * tests/test-apple-remote-protocol.js - the phone-to-TV remote link can only grow safely
 * (Apple TV programme T0, #2332, decision D-044)
 *
 * ELI5
 * ----
 * The phone and the TV talk over a small private language (IHRP/1). A church can have a phone on
 * last month's app and a TV on this month's. So anything NEW added to the language must be used only
 * when the other side has said "I know that one". And the link must never carry the words of a song,
 * a song's title, or a sign-in token: the TV fetches words itself and the phone looks up names itself.
 * This guard reads the Swift source and fails if either promise is broken.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Nothing is typed as a file list: the Swift files come from walking `appApple/`, comments removed first.
 * The ONE typed list is BASELINE, the 21 message cases that existed before capability flags, frozen on
 * purpose: a case NOT in it is "added later" and must be gated.
 *
 *   1. The message cases are read from `enum IHRPMessage` in the tree; every baseline case is still there.
 *   2. Every case added after the baseline appears in `requiredFeature` on a branch that returns a feature,
 *      never in the `return nil` group.
 *   3. EVERY function in app code that frames an outgoing message (`IHRPFramer.encode(`) checks
 *      `requiredFeature` first, so no sending place can skip the capability check.
 *   4. No payload field and no label on a post-baseline case names lyric text, a title, words, a verse,
 *      free text, a token, a password or a secret. (The two baseline pairing tokens are allowed; they
 *      are pairing credentials that existed before this guard.)
 *   5. Self-tests: a mutated copy of the real source is judged red by the same functions.
 *
 * Mutations tried when this was written (each turned it red, then was restored): adding a new case with
 * no `requiredFeature` branch; adding it to the `return nil` group; removing the `requiredFeature` check
 * from the TV's send; removing it from the phone's send; adding `lyricText` to the state; adding a `title:`
 * label to a new case; adding a `token:` label to a new case.
 *
 * Usage: node tests/test-apple-remote-protocol.js
 */
import { appSwiftFiles, read, stripSwift, braceBlock as rawBraceBlock, selfTest } from './lib/swift-source.js';

/** The text between balanced braces (the helper returns an object; this wants the text). */
const braceBlock = (code, open) => (rawBraceBlock(code, open) || { text: '' }).text;

selfTest();

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 600) : ''));
}

/** The 21 message cases that existed before capability flags (T0). Frozen on purpose. */
const BASELINE = [
    'hello', 'prepare', 'selectSong', 'nextComponent', 'prevComponent', 'nextLine', 'prevLine', 'jumpLine',
    'setDisplayState', 'scroll', 'setAppearance', 'endControl', 'ping', 'state', 'ack', 'error', 'pong',
    'capabilities', 'pairChallenge', 'pairConfirm', 'pairSuccess',
];
/** Words a payload field or case label may never contain (as whole camel-case words). */
const BANNED_WORDS = ['lyric', 'lyrics', 'title', 'word', 'words', 'verse', 'text', 'token', 'password', 'secret', 'content', 'body', 'caption', 'subtitle'];
/** Exact names that look banned but are numbers or ids: `textScale` is a size multiplier. */
const ALLOWED_NAMES = ['textScale'];

const strip = (s) => stripSwift(s, { blankStrings: true });

function words(name) {
    return name.replace(/([a-z0-9])([A-Z])/g, '$1 $2').toLowerCase().split(/\s+/);
}
function bannedWordIn(name) {
    if (ALLOWED_NAMES.includes(name)) return null;
    return words(name).find((w) => BANNED_WORDS.includes(w)) || null;
}

/** Parse `enum IHRPMessage` into [{name, labels}] from stripped source. */
function messageCases(code) {
    const at = code.search(/enum\s+IHRPMessage\b[^{]*\{/);
    if (at < 0) return [];
    const open = code.indexOf('{', at);
    const body = braceBlock(code, open);
    const cases = [];
    // Top level of the enum only: skip nested braces by working on the raw body lines.
    for (const m of body.matchAll(/^\s*case\s+(\w+)\s*(\(([^)]*)\))?\s*$/gm)) {
        cases.push({ name: m[1], labels: (m[3] || '').split(',').map((p) => p.trim()).filter(Boolean).map((p) => p.split(':')[0].trim()) });
    }
    return cases;
}

/** Body of `requiredFeature`, split into the `return nil` group and the rest. */
function requiredFeatureGroups(code) {
    const at = code.search(/var\s+requiredFeature\b[^{]*\{/);
    if (at < 0) return null;
    const body = braceBlock(code, code.indexOf('{', at));
    const nilAt = body.search(/return\s+nil\b/);
    if (nilAt < 0) return { nilGroup: '', rest: body };
    return { nilGroup: body.slice(0, nilAt + 10), rest: body.slice(nilAt + 10) };
}

function judgeCases(code) {
    const problems = [];
    const cases = messageCases(code);
    const names = cases.map((c) => c.name);
    for (const b of BASELINE) if (!names.includes(b)) problems.push('baseline case missing: ' + b);
    const groups = requiredFeatureGroups(code);
    if (!groups) problems.push('requiredFeature not found');
    for (const c of cases.filter((x) => !BASELINE.includes(x.name))) {
        if (groups) {
            const inNil = new RegExp('\\.' + c.name + '\\b').test(groups.nilGroup);
            const inRest = new RegExp('\\.' + c.name + '\\b[\\s\\S]*return\\s+\\.\\w+|case\\s+\\.' + c.name + '\\b').test(groups.rest);
            if (inNil || !inRest) problems.push('post-baseline case has no feature gate: ' + c.name);
        }
        for (const label of c.labels) {
            const bad = bannedWordIn(label);
            if (bad) problems.push('post-baseline case ' + c.name + ' has a label naming "' + bad + '": ' + label);
        }
    }
    return { problems, names };
}

/** Every `let`/`var` field of every `struct IHRP...` in the given stripped sources. */
function payloadFields(codeByFile) {
    const out = [];
    for (const [file, code] of Object.entries(codeByFile)) {
        for (const m of code.matchAll(/struct\s+(IHRP\w+)\b[^{]*\{/g)) {
            const body = braceBlock(code, code.indexOf('{', m.index));
            for (const f of body.matchAll(/^\s*(?:public\s+)?(?:let|var)\s+(\w+)\s*:/gm)) {
                out.push({ file, struct: m[1], field: f[1] });
            }
        }
    }
    return out;
}
function judgePayloads(codeByFile) {
    const problems = [];
    const fields = payloadFields(codeByFile);
    for (const f of fields) {
        const bad = bannedWordIn(f.field);
        if (bad) problems.push(f.struct + '.' + f.field + ' names "' + bad + '"');
    }
    return { problems, fields };
}

/** Every function that frames an outgoing message must check `requiredFeature`. */
function judgeSenders(codeByFile) {
    const problems = [];
    const senders = [];
    for (const [file, code] of Object.entries(codeByFile)) {
        let from = 0;
        for (;;) {
            const at = code.indexOf('IHRPFramer.encode(', from);
            if (at < 0) break;
            from = at + 1;
            const head = code.lastIndexOf('func ', at);
            if (head < 0) { problems.push(file + ': IHRPFramer.encode outside a function'); continue; }
            const name = (code.slice(head, head + 80).match(/func\s+(\w+)/) || [])[1];
            const open = code.indexOf('{', head);
            const body = braceBlock(code, open);
            if (!body.includes('IHRPFramer.encode(')) continue; // belongs to a different, later function
            senders.push(file + ':' + name);
            if (!/\brequiredFeature\b/.test(body) || !/\bpeerSupports\b/.test(body)) {
                problems.push(file + ': ' + name + ' sends without a capability check');
            }
        }
    }
    return { problems, senders };
}

/* ---- read the real tree ---- */
const files = appSwiftFiles().filter((f) => /\/IHLive\/LANRemote\//.test(f));
const codeByFile = Object.fromEntries(files.map((f) => [f, strip(read(f))]));
const messageFile = files.find((f) => /IHRPMessage\.swift$/.test(f));
check('found IHRPMessage.swift in the tree', !!messageFile);
const messageCode = codeByFile[messageFile] || '';

const cases = judgeCases(messageCode);
check('every baseline message case is still there and every later case is gated', cases.problems.length === 0, cases.problems.join('; '));
check('found at least the 21 baseline cases', cases.names.length >= BASELINE.length, cases.names.length);

const payloads = judgePayloads(codeByFile);
check('found the payload structs (state, capabilities, ...)', payloads.fields.length >= 8, payloads.fields.length);
check('no payload field names lyric text, a title, words, free text or a token', payloads.problems.length === 0, payloads.problems.join('; '));

const senders = judgeSenders(codeByFile);
check('found both sending places (phone and TV)', senders.senders.length >= 2, senders.senders.join(', '));
check('every sending place checks the capability first', senders.problems.length === 0, senders.problems.join('; '));

/* ---- self-tests: mutated copies of the real source are judged red ---- */
const withCase = messageCode.replace(/(\n\s*case\s+pairSuccess\(token: String\))/, '$1\n    case futureProbe(shortCode: String)');
check('self-test: the mutant adds a case', withCase !== messageCode);
check('self-test: a new case with no feature gate is caught', judgeCases(withCase).problems.some((p) => /futureProbe/.test(p)));
const gatedOk = withCase.replace(/\.capabilities, \.pairChallenge, \.pairConfirm, \.pairSuccess:\n(\s*)return nil/, '.capabilities, .pairChallenge, .pairConfirm, .pairSuccess:\n$1return nil\n        case .futureProbe:\n$1return .stateTextScale');
check('self-test: the same case WITH a feature gate passes', judgeCases(gatedOk).problems.length === 0, judgeCases(gatedOk).problems.join('; '));
const inNil = withCase.replace('.capabilities, .pairChallenge,', '.capabilities, .futureProbe, .pairChallenge,');
check('self-test: a new case put in the `return nil` group is caught', judgeCases(inNil).problems.some((p) => /futureProbe/.test(p)));
const titled = gatedOk.replace('case futureProbe(shortCode: String)', 'case futureProbe(title: String)');
check('self-test: a `title:` label on a new case is caught', judgeCases(titled).problems.some((p) => /title/.test(p)));
const tokened = gatedOk.replace('case futureProbe(shortCode: String)', 'case futureProbe(accessToken: String)');
check('self-test: a token label on a new case is caught', judgeCases(tokened).problems.some((p) => /token/.test(p)));
const shortCodeOk = gatedOk;
check('self-test: a short code label on a new case is allowed', judgeCases(shortCodeOk).problems.length === 0);

const payloadFile = files.find((f) => /IHRPPayloads\.swift$/.test(f));
const withLyric = { ...codeByFile, [payloadFile]: codeByFile[payloadFile].replace(/(public let sectionCount: Int\?)/, '$1\n    public let lyricText: String?') };
check('self-test: adding a lyric text field to the state is caught', judgePayloads(withLyric).problems.some((p) => /lyricText/.test(p)));
const withTitle = { ...codeByFile, [payloadFile]: codeByFile[payloadFile].replace(/(public let sectionCount: Int\?)/, '$1\n    public let songTitle: String?') };
check('self-test: adding a title field to the state is caught', judgePayloads(withTitle).problems.some((p) => /songTitle/.test(p)));
check('self-test: textScale (a size) is not mistaken for text', !judgePayloads(codeByFile).problems.some((p) => /textScale/.test(p)));

const tvFile = files.find((f) => /TVListenerActor\+Connections\.swift$/.test(f));
const phoneFile = files.find((f) => /RemoteSessionActor\+Connection\.swift$/.test(f));
for (const [label, file] of [['the TV', tvFile], ['the phone', phoneFile]]) {
    const mutant = { ...codeByFile, [file]: codeByFile[file].replace(/\brequiredFeature\b/g, 'somethingElse') };
    check('self-test: removing the capability check from ' + label + ' is caught', file && judgeSenders(mutant).problems.length > 0);
}

/* ---- S2 (#2334): approving a TV's sign-in from the phone ----
 * The message carries the short code and nothing else; the long device code and any token never ride
 * the LAN link; and an approval is made ONLY from a button's action, never from `.task`, `.onAppear`,
 * a timer or a state change. */
const allFiles = appSwiftFiles().filter((f) => !/\/Tests\//.test(f));
const allCode = Object.fromEntries(allFiles.map((f) => [f, strip(read(f))]));

/** The labels of the `signInRequest` case: must be exactly ['userCode']. */
function judgeSignInMessage(code) {
    const c = messageCases(code).find((x) => x.name === 'signInRequest');
    if (!c) return ['signInRequest case not found'];
    return c.labels.length === 1 && c.labels[0] === 'userCode' ? [] : ['signInRequest labels are [' + c.labels.join(', ') + '], not [userCode]'];
}

/** The LAN-link files must never mention the long device code. */
function judgeNoDeviceCodeOnLink(byFile) {
    const bad = [];
    for (const [file, code] of Object.entries(byFile)) {
        if (!/\/IHLive\/LANRemote\/|TVRemoteControlCoordinator\.swift$/.test(file)) continue;
        if (/\bdeviceCode\b|\bdevice_code\b/.test(code)) bad.push(file.split('/').pop() + ' mentions the device code');
    }
    return bad;
}

/** `.approve()` (the model's approval) may be called only from a Button / bigButton action, never from a lifecycle modifier;
 *  the server call `authDeviceCodeDecide(` only from the live service; the model's private `decide(` only from approve()/notNow(). */
function judgeApprovalOnlyFromButtons(byFile) {
    const problems = [];
    let approveCalls = 0;
    for (const [file, code] of Object.entries(byFile)) {
        const name = file.split('/').pop();
        if (/ApproveTVSignInModel\.swift$/.test(file)) {
            // the private decide is reached only from the two named button actions
            const callers = [...code.matchAll(/func\s+(\w+)\s*\([^)]*\)[^{]*\{/g)].filter((m) => /\bdecide\(approve:/.test(braceBlock(code, code.indexOf('{', m.index)))).map((m) => m[1]);
            const bad = callers.filter((n) => !['approve', 'notNow', 'decide'].includes(n));
            if (bad.length) problems.push(name + ': decide( called from ' + bad.join(', '));
            continue;
        }
        if (/authDeviceCodeDecide\(/.test(code) && !/LiveTVSignInApprovalService\.swift$/.test(file) && !/AuthDeviceCodeApproveEndpoints\.swift$/.test(file)) {
            problems.push(name + ': calls authDeviceCodeDecide outside the live approval service');
        }
        for (const m of code.matchAll(/\.approve\(\)/g)) {
            approveCalls++;
            const lineStart = code.lastIndexOf('\n', m.index) + 1;
            const context = code.slice(Math.max(0, code.lastIndexOf('\n', lineStart - 2) + 1), m.index);
            if (!/\bButton\b|\bbigButton\(/.test(context)) problems.push(name + ': .approve() is not inside a button action');
        }
        for (const mod of ['.task', '.onAppear', '.onChange', '.onReceive', '.onDisappear']) {
            let from = 0;
            for (;;) {
                const at = code.indexOf(mod, from);
                if (at < 0) break;
                from = at + mod.length;
                const open = code.indexOf('{', at);
                if (open < 0 || open - at > 200) continue;
                if (/\.approve\(\)|authDeviceCodeDecide\(|\.notNow\(\)/.test(braceBlock(code, open))) problems.push(name + ': a ' + mod + ' block makes a decision');
            }
        }
    }
    return { problems, approveCalls };
}

/** The phone's approval helper and live service never touch a token. */
function judgePhoneHoldsNoToken(byFile) {
    const bad = [];
    for (const [file, code] of Object.entries(byFile)) {
        if (!/ApproveTVSignInModel\.swift$|LiveTVSignInApprovalService\.swift$|ApproveTVSheet\.swift$/.test(file)) continue;
        if (/\b(?:bearerToken|accessToken|authToken|token)\b/i.test(code)) bad.push(file.split('/').pop() + ' mentions a token');
    }
    return bad;
}

const signInMsgProblems = judgeSignInMessage(messageCode);
check('S2: the signInRequest message carries the short code (userCode) and nothing else', signInMsgProblems.length === 0, signInMsgProblems.join('; '));
check('S2: the long device code never appears in the LAN link or the TV coordinator', judgeNoDeviceCodeOnLink(allCode).length === 0, judgeNoDeviceCodeOnLink(allCode).join('; '));
const approval = judgeApprovalOnlyFromButtons(allCode);
check('S2: approval is called only from a button action', approval.problems.length === 0 && approval.approveCalls >= 1, approval.problems.join('; ') + ' calls=' + approval.approveCalls);
check('S2: the phone helper and live service hold no token', judgePhoneHoldsNoToken(allCode).length === 0, judgePhoneHoldsNoToken(allCode).join('; '));

check('self-test: an extra label on signInRequest is caught', judgeSignInMessage(messageCode.replace('case signInRequest(userCode: String)', 'case signInRequest(userCode: String, deviceCode: String)')).length > 0);
const sheetFile = Object.keys(allCode).find((f) => /ApproveTVSheet\.swift$/.test(f));
const liveFile = Object.keys(allCode).find((f) => /LiveTVSignInApprovalService\.swift$/.test(f));
const modelFile = Object.keys(allCode).find((f) => /ApproveTVSignInModel\.swift$/.test(f));
check('S2: found the sheet, the live service and the model', !!(sheetFile && liveFile && modelFile));
const autoApprove = { ...allCode, [sheetFile]: allCode[sheetFile].replace('.task { await model.begin() }', '.task { await model.begin(); await model.approve() }') };
check('self-test: approving from .task is caught', judgeApprovalOnlyFromButtons(autoApprove).problems.length > 0);
const looseSheet = allCode[sheetFile].replace(/bigButton\([^)]*\) \{ Task \{ await model\.approve\(\) \} \}/, 'Task { await model.approve() }');
check('self-test: an approve call that is not in a button is caught', looseSheet !== allCode[sheetFile] && judgeApprovalOnlyFromButtons({ ...allCode, [sheetFile]: looseSheet }).problems.some((p) => /not inside a button/.test(p)));
const deviceOnLink = { ...allCode, [Object.keys(allCode).find((f) => /IHRPPayloads\.swift$/.test(f))]: 'let deviceCode = 1' };
check('self-test: the device code on the LAN link is caught', judgeNoDeviceCodeOnLink(deviceOnLink).length > 0);
const outside = { ...allCode, 'stray.swift': 'func go() async { _ = try? await api.authDeviceCodeDecide(userCode: "x", approve: true) }' };
check('self-test: a decision call outside the live service is caught', judgeApprovalOnlyFromButtons(outside).problems.length > 0);
const tokenized = { ...allCode, [modelFile]: allCode[modelFile] + '\nlet token = 1' };
check('self-test: a token in the phone helper is caught', judgePhoneHoldsNoToken(tokenized).length > 0);
/** `begin()` (what runs when the sheet opens) must not decide anything. */
function judgeBeginDoesNotDecide(code) {
    const at = code.search(/func\s+begin\s*\(\s*\)[^{]*\{/);
    if (at < 0) return ['begin() not found'];
    return /\bapprove\(\)|\bnotNow\(\)|\bdecide\(/.test(braceBlock(code, code.indexOf('{', at))) ? ['begin() makes a decision'] : [];
}
check('S2: opening the sheet (begin) never approves or denies', judgeBeginDoesNotDecide(allCode[modelFile]).length === 0, judgeBeginDoesNotDecide(allCode[modelFile]).join('; '));
const selfApprove = allCode[modelFile].replace(/(func\s+begin\s*\(\s*\)[^{]*\{)/, '$1 await approve()');
check('self-test: begin() approving by itself is caught', selfApprove !== allCode[modelFile] && judgeBeginDoesNotDecide(selfApprove).length > 0);

const stray = { ...codeByFile, 'stray.swift': 'func sneak() { _ = try? IHRPFramer.encode(Data()) }' };
check('self-test: a new sending place with no check is caught', judgeSenders(stray).problems.some((p) => /sneak/.test(p)));

if (failures > 0) {
    console.log('\n' + failures + ' check(s) FAILED');
    process.exit(1);
}
console.log('\nAll checks passed.');
