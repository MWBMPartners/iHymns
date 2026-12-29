/**
 * iHymns — v2 editor: pending-host.js (#2287, #2288, plan step P8)
 *
 * ELI5: some small panels (alternative titles, recording IDs) are mounted from
 * inside the Metadata tab, which does not hand them the editor shell's "Save"
 * hooks. This tiny module is the shortcut: the shell says once, before it mounts
 * the tabs, "here are my Save hooks", and any panel can then ask for its own
 * waiting list. A change made in the panel waits there until the person presses
 * Save, exactly like every other tab.
 *
 * DETAILED:
 *   - `setPendingHost(ctx)` is called by editor2.php's mountTabs() with the same
 *     ctx the tabs get (registerFlush, registerPending, pendingOptions). A new
 *     call forgets the previous song's lists.
 *   - `getPendingQueue(tab, songId)` returns ONE list per (tab, song) for the life
 *     of that host, so a panel that is torn down and mounted again (the Metadata
 *     tab does that whenever the `song` slice changes) keeps what was waiting.
 *     The list is registered with the shell once (registerPending + registerFlush).
 *   - Without a host (a test harness, a page that is not the editor shell) the
 *     list is "immediate": queueWrite() sends at once, which is the old behaviour,
 *     so nothing is lost for a caller that has no Save button.
 *   - `queueWrite(q, key, op, send)` records `op` (a small description) so the panel
 *     can draw the waiting change, then queues `send`. The panel never sends by
 *     itself.
 *   - `straightAwayNote()` draws the "This happens straight away" line used by
 *     the panels whose actions act on files, other songs or the whole record
 *     (plan section 4 item 8).
 *
 * No server call is made here.
 *
 * @see docs/plans/editor-safety-and-timezones-2286.md  sections 2.4, 4
 * @see ./pending-writes.js
 */
import { createPendingWrites } from './pending-writes.js';

let host = null;

/** Called by the shell before it mounts the tabs. Pass null to clear. */
export function setPendingHost(ctx) {
    host = ctx && typeof ctx.registerPending === 'function'
        ? { ctx, queues: new Map() }
        : null;
}

/**
 * @param {string} tab      short name used in the list's own key
 * @param {string} songId   the open song
 * @returns {{pw: object, ops: Map<string, object>, view: ?{render: Function}, immediate: boolean}}
 */
export function getPendingQueue(tab, songId) {
    const id = String(tab) + ':' + String(songId || '');
    if (host && host.queues.has(id)) { return host.queues.get(id); }
    const shell = (host && host.ctx.pendingOptions) || {};
    const q = { pw: null, ops: new Map(), view: null, immediate: !host };
    const shellChange = typeof shell.onChange === 'function' ? shell.onChange : null;
    q.pw = createPendingWrites(Object.assign({ phase: 'content' }, shell, {
        tab: String(tab),
        restore: undefined,   // these lists are not kept in the private draft: a draft that cannot be restored is a trap
        onChange: (apiObj) => {
            // forget the description of anything that left the list (sent, cancelled or discarded)
            for (const k of Array.from(q.ops.keys())) { if (!q.pw.has(k)) { q.ops.delete(k); } }
            if (shellChange) { try { shellChange(apiObj); } catch (_e) { /* a status label must never break a save */ } }
            if (q.view && typeof q.view.render === 'function') { try { q.view.render(); } catch (_e) { /* ignore */ } }
        },
    }));
    if (host) {
        host.queues.set(id, q);
        host.ctx.registerPending(q.pw);
        if (typeof host.ctx.registerFlush === 'function') { host.ctx.registerFlush(function flushPending(opts) { return q.pw.flush(opts); }); }
    }
    return q;
}

/** Queue one change; `op` is what the panel needs to draw it while it waits. */
export function queueWrite(q, key, op, send, opts) {
    q.ops.set(String(key), op);
    q.pw.queue(String(key), op, send, opts);
    if (q.immediate) { return q.pw.flush(); }
    return Promise.resolve(0);
}

/** Forget a waiting change without sending it. */
export function cancelWrite(q, key) {
    q.ops.delete(String(key));
    q.pw.cancel(String(key));
}

/** The waiting changes, oldest first, as [key, op]. */
export function waitingOps(q) {
    return Array.from(q.ops.entries()).filter(([k]) => q.pw.has(k));
}

/** A muted line for actions that cannot wait for Save. */
export function straightAwayNote(text) {
    const el = document.createElement('div');
    el.className = 'form-text small text-body-secondary';
    el.setAttribute('data-straight-away', '1');
    el.textContent = text || 'This happens straight away. It is not held back until you press Save, and Discard does not undo it.';
    return el;
}
