/**
 * tests/test-editor-deferred-writes.js — v2 editor text edits wait for Save (#2287, #2288, D-024)
 *
 * ELI5: the song editor must not write typed text to the live database on its
 * own. Every tab that used to run a hidden "save after a pause" timer now puts
 * the change in the shared waiting list (v2/pending-writes.js). This reads the
 * source of the tabs and fails if a tab grows its own save timer again, or
 * forgets to hand its list to the shell.
 *
 * FIRST SCOPE (plan section 6.3, step P6): the text-field tabs. Later steps (P7,
 * P8) widen it to checkboxes, selects, registry writes and the other panels.
 *
 * Derived from the tree, not typed (rule #34): the tabs are every file under
 * v2/ that calls `registerFlush(`; the straight-away actions are the exported
 * list in pending-writes.js, checked against the real api-client methods.
 *
 * Mutation log (each broken, the named check went red, then restored):
 *   1. put `const SAVE_DEBOUNCE_MS = 500;` back in credits-tab.js      -> "no tab keeps its own save timer"
 *   2. delete `registerPending(pw);` from links-tab.js                  -> "hands its waiting list to the shell"
 *   3. rename a STRAIGHT_AWAY entry to a method that does not exist    -> "straight-away list names real api methods"
 *   4. put `Promise.all(flushers` back into the Save handler           -> "Save runs tabs one after another"
 *   P8 (all v2 files):
 *   5. call `api.attachTag(songId, clean)` straight from detach()/a click handler in tags-tab.js -> "api.attachTag( is only called from a queued send"
 *   6. change `queueWrite(q, 'arrangement'` to a direct `sendArrangement(next)` in attemptSet   -> "api.updateArrangement( is only called from a queued send"
 *   7. call `api.deleteComponent(` directly in removeComponent() of structure-tab.js            -> "api.deleteComponent( is only called from a queued send"
 *   8. remove straightAwayNote( from counterparts-panel.js                                      -> "counterparts-panel.js labels its straight-away actions"
 *   9. add a NEW write call (`api.upsertCredit(`-style) to a new v2 file with no queue        -> "no un-queued write in any v2 file"
 *
 *   node tests/test-editor-deferred-writes.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripBlockComments } from './lib/strip-source.js';
import { STRAIGHT_AWAY_ACTIONS } from '../appWeb/public_html/manage/editor/v2/pending-writes.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const EDITOR = path.join(here, '..', 'appWeb', 'public_html', 'manage', 'editor');
const V2 = path.join(EDITOR, 'v2');

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};
/** source with block and line comments removed, so a comment that DESCRIBES a timer cannot trip or satisfy a check */
const code = (file) => stripBlockComments(fs.readFileSync(file, 'utf8')).split('\n').map((l) => l.replace(/(^|\s)\/\/.*$/, '$1')).join('\n');

const files = fs.readdirSync(V2).filter((f) => f.endsWith('.js'));
const tabs = files.filter((f) => f !== 'pending-host.js' && /registerFlush\(/.test(code(path.join(V2, f))));   // pending-host.js is the shared helper that hands the SHELL's hooks to panels
check('the tab list is derived from the tree and not empty', tabs.length >= 5, tabs.join(','));
for (const must of ['metadata-tab.js', 'structure-tab.js', 'credits-tab.js', 'links-tab.js', 'media-tab.js']) {
    check(`${must} is one of the derived tabs`, tabs.includes(must));
}

for (const f of tabs) {
    const src = code(path.join(V2, f));
    check(`${f}: uses the shared waiting list`, /createPendingWrites\(/.test(src));
    check(`${f}: hands its waiting list to the shell`, /registerPending\(pw\)/.test(src));
    check(`${f}: still hands its flush to ctx.registerFlush (the single send path)`, /registerFlush\(flushPending\)/.test(src) && /function flushPending\(\)\s*\{\s*return pw\.flush\(\);/.test(src));
    check(`${f}: no tab keeps its own save timer`, !/SAVE_DEBOUNCE_MS|\bsaveTimers?\b|\bannoTimers\b|\bpendingSaves?\b|\bannoPending\b/.test(src));
    check(`${f}: its edit handler queues instead of sending`, /pw\.queue\(/.test(src));
}

// the typed-text writes are only reachable through a queued send
const meta = code(path.join(V2, 'metadata-tab.js'));
check('metadata text fields go through debouncedSave -> pw.queue', /function debouncedSave\(field, value\)\s*\{\s*pw\.queue\(/.test(meta));
const struct = code(path.join(V2, 'structure-tab.js'));
check('lyric and chord edits go through debouncedSave -> pw.queue', /function debouncedSave\(comp\)\s*\{[\s\S]{0,200}pw\.queue\(/.test(struct));

// straight-away list = real api methods
const apiSrc = code(path.join(V2, 'api-client.js'));
const apiMethods = new Set(Array.from(apiSrc.matchAll(/^\s{4}([A-Za-z]+):\s*\(/gm)).map((m) => m[1]));
const missing = STRAIGHT_AWAY_ACTIONS.filter((n) => !apiMethods.has(n));
check('the straight-away list names real api methods', missing.length === 0, missing.join(','));
const writes = new Set(Array.from(apiSrc.matchAll(/^\s{4}([A-Za-z]+):[^\n]*postJson\(/gm)).map((m) => m[1]));
check('api-client write methods were derived from the tree', writes.size > 20, String(writes.size));

// shell
const shell = code(path.join(EDITOR, 'editor2.php'));
check('the shell hands every tab ctx.registerPending and the policy', /registerPending:\s*\(pw\)/.test(shell) && /pendingOptions:\s*\{\s*policy:\s*savePolicy/.test(shell));
check('Save runs tabs one after another (never Promise.all over the flushers)', !/Promise\.all\(flushers\.map\(\(fn\) => Promise\.resolve\(fn\(\)\)\.catch\(\(\) => 1\)\)\)/.test(shell) && /for \(const fn of flushers\.slice\(\)\)/.test(shell));
check('the Save button runs the coordinator (one Save at a time)', /saveBtn\.addEventListener\('click', \(\) => \{ saveNow\(\)/.test(shell));
check('auto-save only sends the content phase', /pendings\.filter\(\(q\) => q\.phase === 'content'\)/.test(shell));
check('the open song registers ONE unsaved source with Ctrl+S armed', /registerSource\(\{\s*id: 'editor-v2', kind: 'editor'/.test(shell) && /armDocument\(document, window/.test(shell));
check('a song switch asks Save / Discard / Stay when something waits', /isDirty\(\)\) \{\s*const ran = await guardAction\(/.test(shell));
check('the old "edits save instantly" claim is gone', !/edits save instantly/.test(shell));
check('no silent flush before a re-open any more (P7: identity runs last)', !/o\.flush\b|flush:\s*true|await Promise\.all\(flushers/.test(shell));
check('the songbook re-key re-opens the song without a flush', /loadSong\(newId,\s*\{\s*force:\s*true\s*\}\)/.test(shell));
check('Save sends registry then identity, each only when nothing failed before it', /for \(const phase of \['registry', 'identity'\]\)/.test(shell) && /if \(failed\) \{[\s\S]{0,260}continue;/.test(shell));
check('auto-save names what is waiting for a manual Save', /Waiting for Save: /.test(shell));

// ---- P7: registry and identity writes (tune, holders, work, songbook, number) ----
const REGISTRY_WRITES = ['setSongTune', 'setCopyrightHolder', 'setCopyrightHolders', 'setSongWork', 'autolinkWork'];
const regMissing = REGISTRY_WRITES.filter((n) => !apiMethods.has(n));
check('the registry writes named here are real api methods', regMissing.length === 0, regMissing.join(','));
check('the registry writes are not on the straight-away list', REGISTRY_WRITES.every((n) => !STRAIGHT_AWAY_ACTIONS.includes(n)));
check('metadata has a registry queue and an identity queue', /tab:\s*'metadata-registry',\s*phase:\s*'registry'/.test(meta) && /tab:\s*'metadata-identity',\s*phase:\s*'identity'/.test(meta));
check('registry and identity queues never get an auto-save timer', /\{\s*onAutoSave:\s*null\s*\}/.test(meta) && /slowOptions/.test(meta));
check('both slow queues are handed to the shell', /registerPending\(pwRegistry\)/.test(meta) && /registerPending\(pwIdentity\)/.test(meta));
check('the slow queues stay out of private drafts (no restore function)', !/tab:\s*'metadata-(registry|identity)'[^)]*restore/.test(meta));
// every registry write sits inside a function that is only reached through pwRegistry.queue
for (const name of REGISTRY_WRITES) {
    const re = new RegExp('\\bapi\\.' + name + '\\(', 'g');
    let m, n = 0, bad = [];
    while ((m = re.exec(meta)) !== null) {
        n++;
        const before = meta.slice(0, m.index);
        const fn = Array.from(before.matchAll(/function\s+([A-Za-z_]+)\s*\(/g)).pop();
        const fname = fn ? fn[1] : null;
        const viaQueue = fname && new RegExp('pwRegistry\\.queue\\([^;]{0,400}\\b' + fname + '\\(').test(meta);
        const inlineQueue = /pwRegistry\.queue\([^;]*$/.test(before.slice(-700));
        if (!(viaQueue || inlineQueue)) { bad.push(name + ' in ' + fname); }
    }
    check(`api.${name}( is only called from a registry-queue send`, n > 0 && bad.length === 0, bad.join('; ') || 'no call found');
}
/* #2597 - the one registry write made from a panel rather than the Metadata tab. */
const singerSrc = code(path.join(V2, 'voices-panel.js'));
check('registerVocalSinger is a real write method and not straight-away', writes.has('registerVocalSinger') && !STRAIGHT_AWAY_ACTIONS.includes('registerVocalSinger'));
check('api.registerVocalSinger( is only called from the singer queue', (singerSrc.match(/\bapi\.registerVocalSinger\(/g) || []).length === 1 && /singerQueue\.queue\([^;]{0,200}api\.registerVocalSinger\(/.test(singerSrc));
check('the singer queue is a registry queue the shell is handed', /phase:\s*'registry',\s*onAutoSave:\s*null/.test(struct) && /registerPending\(pwSingers\)/.test(struct));
// the metadata write core is reached only through a queue
const saveCalls = Array.from(meta.matchAll(/(.{0,12})\bsave\(/g)).map((m) => m[1]);
const stray = saveCalls.filter((pre) => !/(function\s|=>\s|return\s)$/.test(pre));
check('metadata save() is only ever called from a queued send', stray.length === 0, JSON.stringify(stray));
check('the songbook select and the number field queue in the identity phase', /queueIdentity\(field, target/.test(meta) && /field === 'number'\) \{ queueIdentity\(field, val\)/.test(meta));
check('checkboxes queue instead of saving', /queueValue\(field, input\.checked \? 1 : 0\)/.test(meta));
check('a re-key is handed to the shell only after the last identity change', /pwIdentity\.size\(\) <= 1/.test(meta) && !/try \{ onSongIdChange\(res\.previousId/.test(meta));
check('the "will be created when you save" hint exists for tune, work and publisher', /'tune'/.test(meta) && /'work'/.test(meta) && /'publisher'/.test(meta) && /will be created when you save/.test(meta));
check('a new record is never found-or-created on blur: the change handlers only queue', /addEventListener\('change', \(\) => \{ queueTune\(/.test(meta) && /addEventListener\('change', \(\) => \{ queueHolder\(/.test(meta) && /pwRegistry\.queue\('work'/.test(meta) && /pwRegistry\.queue\('autolink'/.test(meta));
// structure: the section's own settings queue with its text
const structBare = struct.split('\n').filter((l) => /^\s*saveComponent\(comp\);/.test(l));
check('structure type / number / label / language / source-work changes queue instead of saving', structBare.length === 0, String(structBare.length) + ' bare saveComponent(comp); calls');

// ---- P8: EVERY v2 file (tags, alt titles, external IDs, arrangement, section add/delete/reorder, voices) ----
/**
 * Where the unclosed-parenthesis stack stands at `idx`: the names of the calls that are still open there.
 * Strings are skipped so a bracket inside text cannot confuse it. Good enough for this codebase's own style.
 */
function openCallsAt(src, idx) {
    const stack = [];
    let quote = null;
    for (let i = 0; i < idx; i++) {
        const c = src[i];
        if (quote) { if (c === '\\') { i++; } else if (c === quote) { quote = null; } continue; }
        if (c === "'" || c === '"' || c === '`') { quote = c; continue; }
        if (c === '(') { const m = /([A-Za-z_$][\w$.]*)\s*$/.exec(src.slice(Math.max(0, i - 60), i)); stack.push(m ? m[1] : ''); }
        else if (c === ')') { stack.pop(); }
    }
    return stack;
}
const QUEUE_CALL = /(^|\.)(queue|queueWrite)$/;
/** every `function name(` body in the file, by brace matching */
function namedFunctions(src) {
    const out = new Map();
    for (const m of src.matchAll(/function\s+([A-Za-z_$][\w$]*)\s*\(/g)) {
        let i = src.indexOf('{', m.index + m[0].length);
        // skip the parameter list's own braces by finding the ')' that closes it first
        let depthP = 1, j = m.index + m[0].length;
        while (j < src.length && depthP > 0) { if (src[j] === '(') depthP++; else if (src[j] === ')') depthP--; j++; }
        i = src.indexOf('{', j);
        if (i < 0) { continue; }
        let d = 0, k = i;
        for (; k < src.length; k++) { if (src[k] === '{') d++; else if (src[k] === '}') { d--; if (d === 0) { break; } } }
        out.set(m[1], { start: i, end: k });
    }
    return out;
}
/** the spans of every queue(...) / queueWrite(...) argument list */
function queueSpans(src) {
    const spans = [];
    for (const m of src.matchAll(/(?:^|[^\w$])((?:[A-Za-z_$][\w$]*\.)*(?:queue|queueWrite))\s*\(/g)) {
        const open = m.index + m[0].length - 1;
        let d = 0, k = open, quote = null;
        for (; k < src.length; k++) {
            const c = src[k];
            if (quote) { if (c === '\\') { k++; } else if (c === quote) { quote = null; } continue; }
            if (c === "'" || c === '"' || c === '`') { quote = c; continue; }
            if (c === '(') d++; else if (c === ')') { d--; if (d === 0) { break; } }
        }
        spans.push({ start: open, end: k });
    }
    return spans;
}
/** functions whose name is reached from inside a queue call, directly or through other functions that are */
function reachableFromQueue(src) {
    const fns = namedFunctions(src);
    const reach = new Set();
    const mentions = (text) => Array.from(fns.keys()).filter((n) => new RegExp('(^|[^\\w$.])' + n.replace(/\$/g, '\\$') + '\\s*\\(').test(text));
    for (const sp of queueSpans(src)) { mentions(src.slice(sp.start, sp.end)).forEach((n) => reach.add(n)); }
    let grew = true;
    while (grew) {
        grew = false;
        for (const n of Array.from(reach)) {
            const f = fns.get(n);
            for (const m of mentions(src.slice(f.start, f.end))) { if (!reach.has(m)) { reach.add(m); grew = true; } }
        }
    }
    return { reach, fns };
}
const WRITE_METHODS = Array.from(writes);
/**
 * Calls that are deliberately NOT queued, each with the reason. A stale entry (the call no longer exists) fails
 * the check below, so this list cannot rot (rule #34).
 */
const UNQUEUED_ALLOWED = {
    'reflow-modal.js': { replaceComponents: 'an explicit "Apply" click in a confirm modal, not a typed edit' },
    'revisions-tab.js': { updateMetadata: 'reverting a field is an explicit, confirmed action on the revision list (labelled "happens straight away")' },
    'enrichment-panel.js': { upsertLineTranslation: 'per-line translations and notes anchor on line ids; moving them to the Save list is a later step', upsertLineAnnotation: 'same', deleteLineTranslation: 'same', deleteLineAnnotation: 'same' },
};
const ownedElsewhere = new Set(['links-tab.js', 'credits-tab.js']);   // P11 owns these two; P6 already queued their typed edits
const callRe = (m) => new RegExp('\\b(?:api|editorApi)\\.' + m + '\\(', 'g');
const unqueued = [];
const staleAllowed = [];
let writeCalls = 0;
for (const f of files) {
    if (f === 'api-client.js' || f === 'pending-writes.js') { continue; }
    const src = code(path.join(V2, f));
    const { reach, fns } = reachableFromQueue(src);
    for (const m of WRITE_METHODS) {
        if (STRAIGHT_AWAY_ACTIONS.includes(m)) { continue; }
        let found = 0;
        for (const hit of src.matchAll(callRe(m))) {
            found++; writeCalls++;
            const inQueueArg = openCallsAt(src, hit.index).some((n) => QUEUE_CALL.test(n));
            const inReachable = Array.from(reach).some((n) => { const r = fns.get(n); return hit.index > r.start && hit.index < r.end; });
            const allowed = UNQUEUED_ALLOWED[f] && UNQUEUED_ALLOWED[f][m];
            if (!inQueueArg && !inReachable && !allowed && !ownedElsewhere.has(f)) { unqueued.push(`${f}: api.${m}(`); }
        }
        if (UNQUEUED_ALLOWED[f] && UNQUEUED_ALLOWED[f][m] && !found) { staleAllowed.push(`${f}: ${m}`); }
    }
}
check('v2 write calls were derived from the whole tree', writeCalls > 15, String(writeCalls));
for (const m of ['attachTag', 'detachTag', 'addAltTitle', 'deleteAltTitle', 'addExternalId', 'deleteExternalId', 'updateArrangement', 'upsertComponent', 'deleteComponent', 'reorderComponents']) {
    const hits = files.filter((f) => f !== 'api-client.js').flatMap((f) => Array.from(code(path.join(V2, f)).matchAll(callRe(m))).map(() => f));
    const bad = unqueued.filter((u) => u.endsWith('api.' + m + '('));
    check(`api.${m}( is only called from a queued send`, hits.length > 0 && bad.length === 0, bad.join('; ') || 'no call found');
}
check('no un-queued write in any v2 file (the typed list above is only for the named exceptions)', unqueued.length === 0, unqueued.join('; '));
check('every named exception still exists (a stale entry fails)', staleAllowed.length === 0, staleAllowed.join('; '));
check('no write method is both queued-by-rule and on the straight-away list', WRITE_METHODS.filter((m) => ['attachTag', 'detachTag', 'addAltTitle', 'deleteAltTitle', 'addExternalId', 'deleteExternalId', 'updateArrangement', 'upsertComponent', 'deleteComponent', 'reorderComponents'].includes(m) && STRAIGHT_AWAY_ACTIONS.includes(m)).length === 0);

// every panel that holds a waiting list hands it to the shell: through ctx (tabs) or through pending-host.js (panels inside a tab)
for (const f of ['tags-tab.js', 'alt-titles-panel.js', 'external-ids-panel.js', 'arrangement-editor.js']) {
    const src = code(path.join(V2, f));
    check(`${f}: gets its waiting list from the shell through pending-host.js`, /getPendingQueue\(/.test(src) && /queueWrite\(/.test(src));
}
const host = code(path.join(V2, 'pending-host.js'));
check('pending-host.js registers each list with the shell once (registerPending + registerFlush)', /host\.ctx\.registerPending\(q\.pw\)/.test(host) && /host\.ctx\.registerFlush\(/.test(host) && /host\.queues\.has\(id\)/.test(host));
check('the shell hands its hooks to pending-host.js before mounting the tabs and clears them on teardown', /setPendingHost\(ctx\);/.test(shell) && /setPendingHost\(null\);/.test(shell) && shell.indexOf('setPendingHost(ctx);') < shell.indexOf('mountStructureTab(byId'));
check('the pending-host lists never go in the private draft (no restore function)', /restore:\s*undefined/.test(host));

// structure: add / delete / reorder / voices wait for Save, in an order that works
check('structure-tab.js keeps section deletes and the reorder in their own list, registered after the section list', /const pwOps = createPendingWrites\(/.test(struct) && struct.indexOf('registerPending(pw);') < struct.indexOf('registerPending(pwOps);') && struct.indexOf('registerPending(pwOps);') < struct.indexOf('registerPending(pwVoices);'));
check('a new section is queued, not created on the spot', /function addComponent\(\) \{[\s\S]{0,700}debouncedSave\(comp\);/.test(struct) && !/async function addComponent/.test(struct));
check('the reorder is built from section ids at SEND time and always re-queued last (rule #51: by identity, never by position)', /function queueReorder\(\) \{\s*pwOps\.cancel\('reorder'\);/.test(struct) && /filter\(\(c\) => c\.id\)\.map\(\(c\) => c\.id\)/.test(struct) && /if \(pwOps\.has\('reorder'\)\) \{ queueReorder\(\); \}/.test(struct));
check('removing a section forgets its queued edit and its queued voice before the delete is queued', /function removeComponent\(comp\) \{\s*pw\.cancel\(comp\._key\);\s*pwVoices\.cancel\(comp\._key\);/.test(struct));
check('the per-line language change from the enrichment panel waits for Save', /saveComponent:\s*\(c\) => \{ debouncedSave\(c\); \}/.test(struct));
check('no direct section save is left (no ensureSaved, no bare saveComponent(comp); statement)', !/function ensureSaved/.test(struct) && !struct.split('\n').some((l) => /^\s*(await\s+)?saveComponent\(comp\);/.test(l)));
const voices = code(path.join(V2, 'voices-panel.js'));
check('the voices panel no longer saves a section itself (no ensureSaved / ensureSaved( call)', !/ensureSaved\s*\(/.test(voices));
check('a voice assignment that must wait goes into the shell list and is sent only if the lines are unchanged (rule #51)', /voiceQueue\.queue\(/.test(voices) && /JSON\.stringify\(Array\.isArray\(comp\.lines\)/.test(voices) && /!== snapshot/.test(voices));

// straight-away labels: every v2 file that calls a straight-away action on files / other songs / the record says so
const LABEL_NEEDED = ['media-tab.js', 'counterparts-panel.js', 'revisions-tab.js', 'voices-panel.js'];
const usesStraightAway = files.filter((f) => f !== 'api-client.js' && f !== 'pending-writes.js' && STRAIGHT_AWAY_ACTIONS.some((m) => callRe(m).test(code(path.join(V2, f)))));
for (const f of LABEL_NEEDED) {
    check(`${f} calls a straight-away action (so it must be labelled)`, usesStraightAway.includes(f));
    check(`${f} labels its straight-away actions`, /straightAwayNote\(/.test(code(path.join(V2, f))));
}
const unlabelled = usesStraightAway.filter((f) => !/straightAwayNote\(/.test(code(path.join(V2, f))) && !['sidebar.js', 'new-song-wizard.js'].includes(f));
check('every other v2 file that calls a straight-away action is named in the label list above', unlabelled.length === 0, unlabelled.join(','));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
