/**
 * iHymns — v2 editor: pending-writes.js (#2287, #2288)
 *
 * ELI5: when someone types in the song editor, the change is NOT sent to the
 * database straight away (decision D-024). It waits in a small queue, one
 * queue per tab, until they press Save (or Ctrl/Cmd+S). If an admin has
 * switched auto-save on, the queue is emptied by itself after the chosen
 * number of quiet seconds instead. A change that fails to save stays in the
 * queue, so it is never silently lost.
 *
 * DETAILED: this replaces the five hand-copied `SAVE_DEBOUNCE_MS` timer +
 * `pending` map + `flushPending()` blocks that lived in metadata-tab,
 * structure-tab, credits-tab, links-tab and media-tab. Each tab makes one
 * queue with createPendingWrites() and hands its `flush` to the shell through
 * the existing `ctx.registerFlush` (still the single path the Save button
 * uses) and the queue itself through `ctx.registerPending` (so the shell can
 * ask "is anything unsaved?", draw the status label, write the private draft
 * and discard on request).
 *
 * Rules the queue keeps (plan section 2.4, risk R2):
 *   - An entry is removed ONLY when its send succeeded AND nobody queued a
 *     newer value for the same key while it was in flight (a stamp check, the
 *     same idea as `clearUnsentIf()` in js/modules/unsent-edits.js).
 *   - A failed entry stays queued (the old code cleared the map BEFORE the
 *     results came back, so a failure was lost).
 *   - Entries are sent one at a time, in the order they were first queued, except
 *     that one queued `first` goes before the rest (a song's language, which
 *     decides how its title is saved). If it fails, the rest wait.
 *   - With auto-save OFF there is no timer at all. With it ON, ONE timer per
 *     queue restarts on every change and calls `autoSave` when it fires; it
 *     never sends by itself, so the shell stays in charge of order.
 *   - `phase` ('content' | 'registry' | 'identity') says WHEN the queue may be
 *     sent. Only 'content' ever runs from auto-save (plan section 4). All
 *     current tabs are 'content'; the registry and identity phases are wired
 *     by a later step (P7) and must not be bypassed.
 *
 * No server call is made here: `send(value)` is the tab's own existing write.
 *
 * @see docs/plans/editor-safety-and-timezones-2286.md  sections 2.4, 4
 * @see docs/decisions/024-editor-autosave-off-by-default.md
 */

export const PHASES = Object.freeze(['content', 'registry', 'identity']);

/**
 * Writes that act on files, on other songs or on the whole record. They are
 * NOT queued: they keep their own button and happen straight away (plan
 * section 4 item 8, settled in section 9 item 3). The guard
 * tests/test-editor-deferred-writes.js reads this list, so there is ONE list
 * and no typed copy beside the test (rule #34).
 */
export const STRAIGHT_AWAY_ACTIONS = Object.freeze([
    // whole-record and other-song actions
    'bulkVerify', 'bulkTagAttach', 'bulkTagDetach', 'bulkMove', 'bulkDelete',
    'duplicateSong', 'deleteSong', 'restoreRevision',
    // media files
    'uploadMedia', 'deleteMedia', 'reorderMedia', 'setMediaVisibility',
    // cross-book links between songs
    'songLinkAdd', 'songLinkRemove', 'songLinkSuggestionDismiss',
    // voice-part definitions and rounds on already-saved sections
    'upsertVocalPart', 'deleteVocalPart', 'assignVocalLines', 'clearVocalLines',
    'upsertVocalSpan', 'deleteVocalSpan', 'upsertRound', 'deleteRound',
]);

let stampCounter = 0;

/**
 * Call this at the moment the person presses Save, and hand the answer to each
 * list's flush({ pressedAt }). The Save may wait behind one already running;
 * a change that only became held after the press is then left waiting, because
 * the person has not seen the warning about it yet.
 */
export function pressMark() { return stampCounter; }

/**
 * @param {object}   o
 * @param {string}   o.tab                    short tab name, used in draft keys
 * @param {string}   [o.phase='content']      one of PHASES
 * @param {object}   [o.policy]               {autoSave:boolean, delayMs:number} from save-policy.js
 * @param {Function} [o.onChange]             called after every change to the queue
 * @param {Function} [o.onAutoSave]           called (no arguments) when the auto-save timer fires
 * @param {Function} [o.restore]              (entries) => void; refreshes controls and calls queue() again. Without it this queue is left out of
 *                                            local drafts, because a draft nobody can restore is a trap.
 * @param {Function} [o.currentBase]          (key) => the value the server holds NOW; lets a draft name fields someone else changed
 * @param {Function} [o.setTimer]             injectable for tests
 * @param {Function} [o.clearTimer]           injectable for tests
 */
export function createPendingWrites(o = {}) {
    const tab = String(o.tab || 'tab');
    const phase = PHASES.includes(o.phase) ? o.phase : 'content';
    const policy = o.policy && typeof o.policy === 'object' ? o.policy : { autoSave: false, delayMs: 15000 };
    const onChange = typeof o.onChange === 'function' ? o.onChange : () => {};
    const onAutoSave = typeof o.onAutoSave === 'function' ? o.onAutoSave : null;
    const restoreFn = typeof o.restore === 'function' ? o.restore : null;
    const currentBase = typeof o.currentBase === 'function' ? o.currentBase : null;
    const setTimer = o.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const clearTimer = o.clearTimer || ((t) => clearTimeout(t));

    /** key -> {key, value, send, base, stamp, hold, first}. Map keeps first-queued order. */
    const entries = new Map();
    let timer = null;
    let chain = Promise.resolve();

    function changed() { try { onChange(api); } catch (_e) { /* a status label must never break a save */ } }
    function stopTimer() { if (timer !== null) { clearTimer(timer); timer = null; } }
    function startTimer() {
        stopTimer();
        if (policy.autoSave !== true || !onAutoSave) { return; }   // auto-save OFF: no timer at all
        if (!Array.from(entries.values()).some((e) => !e.hold)) { return; }   // everything waits for the person
        const ms = Number(policy.delayMs);
        timer = setTimer(() => { timer = null; try { onAutoSave(api); } catch (_e) { /* ignore */ } }, Number.isFinite(ms) && ms > 0 ? ms : 15000);
    }

    /**
     * Put a change in the queue. A second change to the same key replaces the first
     * (and keeps the ORIGINAL `base`, so a draft always knows what the server held).
     * @param {string}   key
     * @param {*}        value  JSON-able description of the change (used for the draft)
     * @param {Function} send   () or (value) => Promise<boolean>; the tab's existing write
     * @param {{base?: *, hold?: boolean, first?: boolean}} [opts]  `hold`: only a Save pressed while it is already held may send it, never auto-save.
     *   `first`: send before the other entries.
     */
    function queue(key, value, send, opts = {}) {
        key = String(key);
        const prev = entries.get(key);
        const base = prev ? prev.base : opts.base;
        entries.set(key, { key, value, send, base, stamp: ++stampCounter, hold: opts.hold === true, first: opts.first === true });
        startTimer();
        changed();
    }

    async function sendOne(entry) {
        let ok = false;
        try { ok = (await entry.send(entry.value)) !== false; } catch (_e) { ok = false; }
        return ok;
    }

    function runFlush(auto, pressedAt) {
        stopTimer();
        const all = Array.from(entries.values());
        const order = [...all.filter((e) => e.first), ...all.filter((e) => !e.first)];
        return (async () => {
            let failures = 0;
            for (const entry of order) {
                // skip an entry that was cancelled or replaced while earlier ones were sending
                const live = entries.get(entry.key);
                if (!live) { continue; }
                if (live.hold && auto) { continue; }              // held: not sent, and not a failure
                /* Held since AFTER Save was pressed: not sent, and Save must not report success. */
                if (live.hold && live.stamp > pressedAt) { failures++; continue; }
                const ok = await sendOne(live);
                if (ok) {
                    // remove only if nobody queued a newer value for this key in flight
                    if (entries.get(entry.key) === live) { entries.delete(entry.key); }
                } else {
                    failures++;
                    if (live.first) { break; }   // the others depend on it: keep them for the next Save
                }
            }
            changed();
            return failures;
        })();
    }

    /**
     * Send everything now, one entry at a time. Resolves to the number that FAILED; never rejects.
     * `{auto: true}` (the auto-save timer) leaves held entries waiting.
     * `{pressedAt}` is pressMark() taken when Save was pressed; without it, this call is the press.
     */
    function flush(opts = {}) {
        const pressedAt = Number.isFinite(opts.pressedAt) ? opts.pressedAt : stampCounter;   // read now, not when the queue runs
        const go = () => runFlush(opts.auto === true, pressedAt);
        const run = chain.then(go, go);
        chain = run.then(() => undefined, () => undefined);
        return run.catch(() => 1);
    }

    /** Send just one key now (used when another feature needs this edit saved first). Resolves true when nothing is left. */
    async function flushKey(key) {
        key = String(key);
        const entry = entries.get(key);
        if (!entry) { return true; }
        const ok = await sendOne(entry);
        if (ok && entries.get(key) === entry) { entries.delete(key); }
        changed();
        return ok && !entries.has(key);
    }

    /** Forget one queued change without sending it (the thing it was about is gone). */
    function cancel(key) {
        if (entries.delete(String(key))) { if (!entries.size) { stopTimer(); } changed(); }
    }

    /** Throw everything away without sending (Discard, or the tab going away). */
    function discard() {
        const had = entries.size > 0;
        entries.clear();
        stopTimer();
        if (had) { changed(); }
    }

    /** What a private draft needs: every queued change with the value the server held. Empty when this queue cannot restore. */
    function snapshot() {
        if (!restoreFn) { return []; }
        return Array.from(entries.values()).map((e) => ({ key: tab + '|' + e.key, base: e.base, value: e.value }));
    }

    /**
     * Hand draft entries back to the tab's own `restore` function, which refreshes its
     * controls and queues each change again with queue() (so it never sends by itself).
     * Returns how many entries were offered.
     */
    function restore(draftEntries) {
        const mine = (draftEntries || []).filter((e) => e && typeof e.key === 'string' && e.key.startsWith(tab + '|'));
        if (!mine.length || !restoreFn) { return 0; }
        const prepared = mine.map((e) => ({ key: e.key.slice(tab.length + 1), value: e.value, base: e.base }));
        try { restoreFn(prepared); } catch (_e) { /* the screen could not be refreshed; nothing is sent */ }
        return prepared.length;
    }

    /** Keys (without the tab prefix) whose server value has moved since the draft was taken (plan R5). */
    function conflicts(draftEntries) {
        if (!currentBase) { return []; }
        const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
        const out = [];
        for (const e of (draftEntries || [])) {
            if (!e || typeof e.key !== 'string' || !e.key.startsWith(tab + '|')) { continue; }
            const key = e.key.slice(tab.length + 1);
            let now; try { now = currentBase(key); } catch (_e) { continue; }
            if (now !== undefined && !same(now, e.base)) { out.push(key); }
        }
        return out;
    }

    const api = {
        tab, conflicts, phase, queue, flush, flushKey, cancel, discard, snapshot, restore,
        size: () => entries.size,
        has: (key) => entries.has(String(key)),
        hasKey: (key) => entries.has(String(key)),
        canRestore: () => restoreFn !== null,
    };
    return api;
}
