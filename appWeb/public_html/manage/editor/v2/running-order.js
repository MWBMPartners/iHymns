/* ==========================================================================
 *  running-order.js — keep the running order on screen with its sections (#2489)
 *
 *  A running order is a list of section positions. The server moves the stored
 *  one when sections are deleted, moved or replaced (includes/running_orders.php);
 *  this keeps what is on screen, and any change still waiting for Save, in step.
 *  Positions are counted as readers count them: a section with no lines has none.
 * ========================================================================== */

import { getPendingQueue, cancelWrite } from './pending-host.js';

const hasLines = (c) => Array.isArray(c && c.lines) && c.lines.length > 0;

/**
 * The order (JSON text or null) after `before` became `after`. A section is followed as the same
 * object, never by its place; one that is gone leaves the order. PURE.
 */
export function remapRunningOrder(json, before, after) {
    let order;
    try { order = JSON.parse(json || 'null'); } catch (_e) { return json; }
    if (!Array.isArray(order) || !order.length) { return json; }
    const was = before.filter(hasLines);
    const now = after.filter(hasLines);
    const out = order.map((i) => now.indexOf(was[Number(i)])).filter((i) => i >= 0);
    return out.length ? JSON.stringify(out) : null;
}

function show(store, json) {
    const song = store.get('song') || {};
    if ((song.ArrangementJson || null) === json) { return; }
    store.update('song', (s) => Object.assign({}, s || {}, { ArrangementJson: json }));
}

/** Call when the screen's section list changes, BEFORE the new list is put in the store. */
export function followSections(store, before, after) {
    const json = (store.get('song') || {}).ArrangementJson || null;
    if (json) { show(store, remapRunningOrder(json, before, after)); }
}

/**
 * Show what the server stored after a section write, and pass on its warning. A running order the
 * person changed and has not saved yet stays on screen: it is sent after the section changes.
 */
export function showServerRunningOrder(store, songId, res, toast) {
    if (res && res.runningOrderNote && toast) { toast(res.runningOrderNote, 'warning'); }
    if (!res || !Object.prototype.hasOwnProperty.call(res, 'arrangement')) { return; }
    if (getPendingQueue('arrangement', songId).pw.has('arrangement')) { return; }
    show(store, res.arrangement ? JSON.stringify(res.arrangement) : null);
}

/**
 * Send the Structure tab's waiting lists before something replaces the sections, so a later Save
 * cannot delete or overwrite what was just pasted, and nothing typed is thrown away. Sent in the
 * order given; a failure stops there. Resolves false when the replacement must not go ahead.
 */
export async function sendWaitingSections(lists, toast) {
    if (!lists.some((q) => q.size() > 0)) { return true; }
    for (const q of lists) {
        if (await q.flush()) {
            if (toast) { toast('Some section changes could not be saved, so nothing was applied. Please press Save and try again.', 'danger'); }
            return false;
        }
    }
    if (toast) { toast('Your unsaved section changes were saved first.', 'info'); }
    return true;
}

/** Paste & Reflow replaced the sections: a running order still waiting for Save means the old ones. */
export function dropWaitingRunningOrder(songId, toast) {
    const q = getPendingQueue('arrangement', songId);
    if (!q.pw.has('arrangement')) { return; }
    cancelWrite(q, 'arrangement');
    if (toast) { toast('Your unsaved running order was for the old sections, so it was not saved. Please check it.', 'warning'); }
}
