/**
 * iHymns - Undo for deleting a set list or a favourite (#2300 W7, D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * When someone deletes a set list or removes a favourite, the item disappears
 * from the screen and a message says "Deleted ... Undo" for ten seconds. Until
 * the ten seconds are up nothing has really been deleted: Undo just shows it
 * again. After that the delete is carried out for real, the normal way (and the
 * server keeps set lists for 30 days under "Recently deleted").
 *
 * This is the public site's side of the ONE Undo helper, `deferDelete()` in
 * undo-delete.js (rule #22): it adds only what the public site needs on top.
 *
 *   deferAccountDelete(app, opts)  hide, offer Undo, commit later - every delete of
 *                                  a set list or favourite goes through this
 *   pendingUndoCount()             how many deletes are still inside their ten seconds
 *   undoAllPending()               give them all back (used when signing out anyway)
 *
 * Things it takes care of:
 *   - The Undo button is a real button inside the message, so Tab reaches it and
 *     Enter or Space presses it. Control-Z (Command-Z on a Mac) also undoes the
 *     latest waiting delete, but only while nobody is typing in a field, so it
 *     never steals the usual text Undo.
 *   - A delete still inside its ten seconds counts as "unsent" at sign-out
 *     (sign-out-guard.js reads pendingUndoCount()), so signing out cannot quietly
 *     drop it.
 *   - Leaving the page sends the delete at once (undo-delete.js does that), and
 *     because the delete is only a local change plus the normal sync, nothing is
 *     lost if the page closes.
 *
 * Docs: https://developer.mozilla.org/docs/Web/API/KeyboardEvent/key
 */

import { deferDelete } from './undo-delete.js';

/** The deletes still inside their ten seconds, oldest first. */
const waiting = [];

let shortcutInstalled = false;

/** True when the person is typing somewhere, so Control-Z must keep its normal meaning. */
function typingInAField(doc) {
    const el = doc && doc.activeElement;
    if (!el) return false;
    const tag = String(el.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || el.isContentEditable === true;
}

function installShortcut(win) {
    if (shortcutInstalled || !win || typeof win.addEventListener !== 'function') return;
    shortcutInstalled = true;
    win.addEventListener('keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey) || e.shiftKey || e.altKey) return;
        if (String(e.key || '').toLowerCase() !== 'z') return;
        if (waiting.length === 0 || typingInAField(win.document)) return;
        e.preventDefault();
        waiting[waiting.length - 1].handle.undo();
    });
}

/** @returns {number} deletes that can still be undone (they have not been carried out yet) */
export function pendingUndoCount() {
    return waiting.length;
}

/** Give every waiting delete back (nothing is deleted). Used when the person signs out anyway. */
export function undoAllPending() {
    for (const entry of [...waiting]) entry.handle.undo();
}

/**
 * Hide, offer Undo for ten seconds, then carry the delete out.
 *
 * @param {object} app  the app (its showToast() shows the message with the Undo button)
 * @param {object} o    as deferDelete(): label, elements, commit, restore, onCommitted, verb
 * @param {object} [deps] test hooks passed to deferDelete (win, setTimer, clearTimer), plus `toast`
 * @returns {{undo:Function, commitNow:Function, state:Function}}
 */
export function deferAccountDelete(app, o, deps = {}) {
    const win = deps.win || (typeof window !== 'undefined' ? window : null);
    installShortcut(win);

    /* deferDelete speaks the shared toast shape ('error'); the public site's toast says 'danger'. */
    const toast = deps.toast || {
        show: (msg, type, ms, action) => app.showToast(msg, type === 'error' ? 'danger' : type, ms, action),
    };

    const entry = { handle: null };
    const settle = () => {
        const i = waiting.indexOf(entry);
        if (i >= 0) waiting.splice(i, 1);
    };
    entry.handle = deferDelete({
        ...o,
        onCommitted: (res) => { settle(); if (typeof o.onCommitted === 'function') o.onCommitted(res); },
        restore: () => { settle(); if (typeof o.restore === 'function') o.restore(); },
    }, { ...deps, win, toast });

    /* It may already be over (no way to show Undo, so it was carried out at once). */
    if (entry.handle.state() === 'pending') waiting.push(entry);
    return entry.handle;
}

if (typeof window !== 'undefined') {
    window.iHymnsAccountUndo = { deferAccountDelete, pendingUndoCount, undoAllPending };
}
