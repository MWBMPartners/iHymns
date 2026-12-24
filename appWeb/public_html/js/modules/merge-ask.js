/**
 * merge-ask.js - ask before adding this device's saved items to an account
 * ========================================================================
 * #2300, plan phase W8 (decisions D-035 / D-036). Copyright (c) MWBM Partners Ltd.
 *
 * ELI5
 * ----
 * You used the app without signing in and saved some favourites and set lists. Now you sign in. Before those are copied
 * into your account, the app asks: "This device has 12 favourites and 2 set lists that aren't in your account. Add them?"
 * You can add them, or keep them only on this device (they are put aside and come back when you sign out). Closing the
 * box adds nothing. Nothing is sent before you answer.
 *
 * Detailed
 * --------
 *  - Pure wording (`mergeAskMessage`) and one asker (`askMergeChoice`) built on the shared dialog in
 *    js/utils/confirm-dialog.js (`chooseDialog`: role alertdialog, focus kept inside, Escape and backdrop = the safe choice).
 *    The safe choice is the LAST one, so "Keep only on this device" is also what closing the box means.
 *  - No Bootstrap (so no shared dialog) means nothing is asked and the safe answer is returned: never a native confirm().
 *  - The decision of WHEN to ask lives in account-data-owner.js (`reconcileDataOwner(..., {askBeforeClaim:true})`) and the
 *    waiting lives in user-auth.js (`_awaitMergeAnswer`); this file only words and shows the question.
 *
 * @module modules/merge-ask
 */

import { chooseDialog } from '../utils/confirm-dialog.js';

/** The two answers. */
export const MERGE_ADD = 'add';
export const MERGE_KEEP = 'keep';

/** Words for each kind of item, singular and plural, in the order they are listed. */
const KINDS = Object.freeze([
    ['favorites', 'favourite', 'favourites'],
    ['setlists', 'set list', 'set lists'],
    ['customTags', 'custom tag', 'custom tags'],
    ['history', 'song in your history', 'songs in your history'],
]);

/** PURE: the sentence the box shows, e.g. "This device has 12 favourites and 2 set lists that aren't in your account. Add them?" */
export function mergeAskMessage(counts) {
    const parts = [];
    let total = 0;
    for (const [id, one, many] of KINDS) {
        const n = Number(counts && counts[id]) || 0;
        if (n > 0) { parts.push(n + ' ' + (n === 1 ? one : many)); total += n; }
    }
    if (parts.length === 0) return '';
    const list = parts.length === 1 ? parts[0] : parts.slice(0, -1).join(', ') + ' and ' + parts[parts.length - 1];
    return 'This device has ' + list + (total === 1 ? " that isn't" : " that aren't") + ' in your account. Add ' + (total === 1 ? 'it' : 'them') + '?';
}

/** PURE: the second paragraph, which says what "Keep only on this device" does. */
export const MERGE_ASK_DETAIL = 'If you keep them only on this device, they are not sent anywhere and they come back here when you sign out.';

/** Wait (briefly) until another dialog, such as the sign-in window that is closing, is gone, so two do not fight over the screen. */
async function waitForQuietScreen(doc, maxMs = 1500) {
    const start = Date.now();
    while (doc.querySelector('.modal.show, .modal.showing') && Date.now() - start < maxMs) {
        await new Promise((r) => setTimeout(r, 50));
    }
}

/**
 * Ask the question. Resolves 'add' only when the person pressed "Add to my account"; anything else (the other button,
 * Escape, a click outside, no dialog available) is 'keep'.
 *
 * @param {object} counts {favorites, setlists, customTags, history}
 * @param {{choose?:Function, doc?:Document, canAsk?:boolean}} [deps] test seams
 * @returns {Promise<'add'|'keep'>}
 */
export async function askMergeChoice(counts, deps = {}) {
    const doc = deps.doc || (typeof document !== 'undefined' ? document : null);
    const canAsk = deps.canAsk !== undefined ? deps.canAsk
        : (typeof window !== 'undefined' && !!(window.bootstrap && typeof window.bootstrap.Modal === 'function'));
    if (!canAsk || !doc) return MERGE_KEEP;   /* cannot show the shared dialog: take the safe answer, send nothing */
    const choose = deps.choose || chooseDialog;
    await waitForQuietScreen(doc);
    const answer = await choose({
        title: 'Add this device\u2019s items to your account?',
        body: mergeAskMessage(counts) + '\n\n' + MERGE_ASK_DETAIL,
        choices: [
            { id: MERGE_ADD, label: 'Add to my account', primary: true },
            { id: MERGE_KEEP, label: 'Keep only on this device' },
        ],
    });
    return answer === MERGE_ADD ? MERGE_ADD : MERGE_KEEP;
}
