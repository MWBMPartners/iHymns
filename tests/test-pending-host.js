/**
 * tests/test-pending-host.js — the shared waiting list for panels inside a tab (#2287, #2288, plan P8)
 *
 * ELI5: the alternative-titles and recording-ID panels live inside the Metadata tab, which does not hand them
 * the editor's Save hooks. v2/pending-host.js is the shortcut. This runs the real module and checks that a change
 * waits, that a panel mounted a second time keeps what was waiting, that the shell is told about each list only
 * once, that Discard forgets the description of a change, and that with no shell a change is sent at once.
 *
 * Mutation log (each broken, the named check went red, then restored):
 *   1. make getPendingQueue() build a new list every call            -> "a second mount keeps the waiting change"
 *   2. drop the `host.queues.has(id)` early return                    -> "the shell is told about each list once"
 *   3. remove the immediate flush in queueWrite()                     -> "with no shell a change is sent at once"
 *   4. drop the op cleanup in onChange                                -> "discard forgets the description of the change"
 *
 *   node tests/test-pending-host.js
 */
import { setPendingHost, getPendingQueue, queueWrite, cancelWrite, waitingOps } from '../appWeb/public_html/manage/editor/v2/pending-host.js';

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};

// ---- no shell: sent at once ----
setPendingHost(null);
let sent = 0;
const lone = getPendingQueue('alt-titles', 'S-1');
await queueWrite(lone, 'add:1', { op: 'add' }, async () => { sent++; return true; });
check('with no shell a change is sent at once', sent === 1 && lone.pw.size() === 0);

// ---- with a shell ----
const pendings = [], flushers = [];
let changes = 0;
setPendingHost({
    registerPending: (pw) => pendings.push(pw),
    registerFlush: (fn) => flushers.push(fn),
    pendingOptions: { policy: { autoSave: false, delayMs: 15000 }, onChange: () => { changes++; }, onAutoSave: () => {} },
});
const q1 = getPendingQueue('alt-titles', 'S-1');
let calls = 0;
await queueWrite(q1, 'add:1', { op: 'add', title: 'X' }, async () => { calls++; return true; });
check('with a shell a change only waits (nothing is sent by itself)', calls === 0 && q1.pw.size() === 1);
check('the shell hears about it', changes > 0);
const q2 = getPendingQueue('alt-titles', 'S-1');
check('a second mount keeps the waiting change', q2 === q1 && q2.pw.size() === 1);
check('the shell is told about each list once', pendings.length === 1 && flushers.length === 1);
check('another song or another tab gets its own list', getPendingQueue('alt-titles', 'S-2') !== q1 && getPendingQueue('tags', 'S-1') !== q1 && pendings.length === 3);
check('the waiting change can be read back for drawing', waitingOps(q1).length === 1 && waitingOps(q1)[0][1].title === 'X');
const failures = await flushers[0]();
check('Save sends it through the registered flush', failures === 0 && calls === 1 && q1.pw.size() === 0);
check('a sent change is no longer described', waitingOps(q1).length === 0);

await queueWrite(q1, 'add:2', { op: 'add' }, async () => false);
check('a failed send stays in the list', (await flushers[0]()) === 1 && q1.pw.size() === 1);
q1.pw.discard();
check('discard forgets the description of the change', waitingOps(q1).length === 0 && q1.ops.size === 0);
await queueWrite(q1, 'add:3', { op: 'add' }, async () => true);
cancelWrite(q1, 'add:3');
check('cancelling a change that never left forgets it', q1.pw.size() === 0 && q1.ops.size === 0);

// a new song resets the shell's lists
setPendingHost({ registerPending: (pw) => pendings.push(pw), registerFlush: (fn) => flushers.push(fn), pendingOptions: {} });
check('a new host starts with fresh lists', getPendingQueue('alt-titles', 'S-1') !== q1);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
