/**
 * tests/test-editor-pending-writes.js — the v2 editor's waiting list for unsaved edits (#2287, #2288)
 *
 * ELI5: in the song editor, typing puts a change in a small waiting list; it is
 * only sent when someone presses Save (or, if an admin switched auto-save on,
 * after the quiet time). This runs the REAL pending-writes.js and checks the
 * promises that keep work from being lost or sent too early.
 *
 * Mutation log (each was broken, the named checks went red, then restored):
 *   1. flush() clearing the map BEFORE the sends came back  -> "a failed change stays queued"
 *   2. removing the stamp check (delete even when re-queued)  -> "an edit made while sending is kept"
 *   3. starting the timer without checking policy.autoSave    -> "auto-save off: no timer at all"
 *   4. flush() sending in parallel (Promise.all)               -> "entries are sent one at a time, in order"
 *
 *   node tests/test-editor-pending-writes.js
 */
import { createPendingWrites, PHASES, STRAIGHT_AWAY_ACTIONS } from '../appWeb/public_html/manage/editor/v2/pending-writes.js';

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};
const tick = () => new Promise((r) => setImmediate(r));
const fakeTimers = () => {
    const t = { list: [], set(fn, ms) { const h = { fn, ms, cleared: false }; t.list.push(h); return h; }, clear(h) { h.cleared = true; } };
    return t;
};

(async () => {
    // --- order, success removes ---------------------------------------
    {
        const log = [];
        const pw = createPendingWrites({ tab: 't' });
        pw.queue('a', 1, async () => { log.push('a-start'); await tick(); log.push('a-end'); return true; });
        pw.queue('b', 2, async () => { log.push('b-start'); log.push('b-end'); return true; });
        check('nothing is sent when queued', log.length === 0 && pw.size() === 2);
        const failed = await pw.flush();
        check('entries are sent one at a time, in order', log.join(',') === 'a-start,a-end,b-start,b-end', log.join(','));
        check('a clean flush reports 0 failures and empties the queue', failed === 0 && pw.size() === 0);
    }
    // --- failure keeps the entry ---------------------------------------
    {
        const pw = createPendingWrites({ tab: 't' });
        pw.queue('a', 1, async () => false);
        pw.queue('b', 2, async () => { throw new Error('boom'); });
        pw.queue('c', 3, async () => true);
        const failed = await pw.flush();
        check('a failed change stays queued', pw.has('a') && pw.has('b') && !pw.has('c'));
        check('failures are counted (a throw counts too)', failed === 2, String(failed));
        // retry succeeds
        pw.queue('a', 1, async () => true);
        pw.queue('b', 2, async () => true);
        check('pressing Save again retries and clears', (await pw.flush()) === 0 && pw.size() === 0);
    }
    // --- re-queue during flight ----------------------------------------
    {
        const pw = createPendingWrites({ tab: 't' });
        let release;
        pw.queue('a', 'old', () => new Promise((r) => { release = r; }));
        const p = pw.flush();
        await tick();
        pw.queue('a', 'new', async () => true);   // typed again while the first send is in flight
        release(true);
        await p;
        check('an edit made while sending is kept', pw.has('a') && pw.size() === 1);
    }
    // --- serial chain ---------------------------------------------------
    {
        const pw = createPendingWrites({ tab: 't' });
        const log = [];
        let release;
        pw.queue('a', 1, () => new Promise((r) => { release = () => { log.push('first-done'); r(true); }; }));
        const p1 = pw.flush();
        await tick();
        pw.queue('b', 2, async () => { log.push('second-sent'); return true; });
        const p2 = pw.flush();
        await tick();
        check('a second Save waits for the first (never in parallel)', !log.includes('second-sent'));
        release();
        await p1; await p2;
        check('the second Save then runs', log.join(',') === 'first-done,second-sent', log.join(','));
    }
    // --- auto-save policy ----------------------------------------------
    {
        const t = fakeTimers();
        let fired = 0;
        const off = createPendingWrites({ tab: 't', policy: { autoSave: false, delayMs: 15000 }, onAutoSave: () => { fired++; }, setTimer: (f, m) => t.set(f, m), clearTimer: (h) => t.clear(h) });
        off.queue('a', 1, async () => true);
        check('auto-save off: no timer at all', t.list.length === 0 && fired === 0);

        const on = createPendingWrites({ tab: 't', policy: { autoSave: true, delayMs: 20000 }, onAutoSave: () => { fired++; }, setTimer: (f, m) => t.set(f, m), clearTimer: (h) => t.clear(h) });
        on.queue('a', 1, async () => true);
        on.queue('a', 2, async () => true);
        check('auto-save on: the timer uses the configured delay', t.list.length === 2 && t.list[1].ms === 20000);
        check('auto-save on: a new change restarts the timer', t.list[0].cleared === true && t.list[1].cleared === false);
        t.list[1].fn();
        check('the timer asks the shell to auto-save; it never sends by itself', fired === 1 && on.size() === 1);
    }
    // --- cancel, discard, snapshot, restore, conflicts ------------------
    {
        const pw = createPendingWrites({ tab: 'meta', restore: (list) => { pw._restored = list; }, currentBase: (k) => (k === 'title' ? 'Server title' : undefined) });
        pw.queue('title', 'Mine', async () => true, { base: 'Old title' });
        pw.queue('title', 'Mine 2', async () => true, { base: 'ignored' });
        check('a second edit keeps the ORIGINAL base', pw.snapshot()[0].base === 'Old title' && pw.snapshot()[0].value === 'Mine 2');
        check('draft keys carry the tab name', pw.snapshot()[0].key === 'meta|title');
        check('conflicts name fields whose server value moved', pw.conflicts(pw.snapshot()).join() === 'title');
        check('restore hands entries to the tab without sending', pw.restore(pw.snapshot()) === 1 && pw._restored[0].key === 'title');
        pw.queue('x', 1, async () => true);
        pw.cancel('x');
        check('cancel forgets one change', !pw.has('x') && pw.has('title'));
        pw.discard();
        check('discard empties the queue', pw.size() === 0);

        const noRestore = createPendingWrites({ tab: 'links' });
        noRestore.queue('all', 'links', async () => true);
        check('a queue that cannot restore is left out of drafts', noRestore.snapshot().length === 0);
    }
    // --- flushKey --------------------------------------------------------
    {
        const pw = createPendingWrites({ tab: 't' });
        let sent = 0;
        pw.queue('a', 1, async () => { sent++; return true; });
        pw.queue('b', 2, async () => { sent++; return true; });
        check('flushKey sends only that key', (await pw.flushKey('a')) === true && sent === 1 && pw.has('b'));
        check('flushKey on nothing is a success', (await pw.flushKey('zzz')) === true);
    }
    // --- `first` (a song's language decides how its title is saved, #2544) ---
    {
        const log = [];
        const pw = createPendingWrites({ tab: 't' });
        let langOk = false;
        pw.queue('title', 'x', async () => { log.push('title'); return true; });
        pw.queue('language', 'de', async () => { log.push('language'); return langOk; }, { first: true });
        check('if the language is not saved, the title waits', (await pw.flush()) > 0 && log.join(',') === 'language' && pw.has('title'), log.join(','));
        log.length = 0; langOk = true;
        await pw.flush();
        check('the language is sent before a title typed earlier', log.join(',') === 'language,title' && pw.size() === 0, log.join(','));
    }
    check('phases are content, registry, identity', PHASES.join() === 'content,registry,identity');
    check('the straight-away list is frozen and non-empty', Object.isFrozen(STRAIGHT_AWAY_ACTIONS) && STRAIGHT_AWAY_ACTIONS.length > 10);

    console.log(`\n${pass} passed, ${fail} failed`);
    process.exit(fail ? 1 : 0);
})();
