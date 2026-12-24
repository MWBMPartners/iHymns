/**
 * history-controls-row.js - the Settings "Viewing history" card: Pause history and Clear history (#2300 phase W14)
 * ============================================================================
 * Pure of the page: it takes the document, the app and the storage, so a test can drive it.
 *
 * ELI5
 * ----
 * Two controls. The switch "Pause history" stops this browser adding songs to Recently Viewed, and (for a signed-in
 * person) tells the account, which then leaves the person's name off new song views. The button "Clear history" asks
 * first, then empties the list here and on the account. If the account cannot be reached the switch is put back to
 * what is really stored and the person is told, so the switch never disagrees with the account.
 *
 * @module modules/history-controls-row
 */

import { STORAGE_PAUSE_HISTORY } from '../constants.js';
import { confirmDialog } from '../utils/confirm-dialog.js';

/** Set the switch from what is stored on this device. */
export function refreshHistoryControlsRow(doc, storage) {
    const toggle = doc.getElementById('setting-pause-history');
    if (!toggle) return;
    let on = false;
    try { on = storage.getItem(STORAGE_PAUSE_HISTORY) === 'true'; } catch (_e) { on = false; }
    toggle.checked = on;
}

/**
 * Wire the card up (safe to call every time the page is drawn).
 *
 * @param {Document} doc
 * @param {object} app needs `history` (setPaused, clearAll) and optionally `showToast`
 * @param {Storage} storage
 * @param {{confirm?: Function}} [deps] test hook for the question dialog
 */
export function bindHistoryControlsRow(doc, app, storage, deps = {}) {
    const toggle = doc.getElementById('setting-pause-history');
    const clearBtn = doc.getElementById('setting-clear-history-btn');
    const toast = (m, t, ms) => { try { app.showToast?.(m, t, ms); } catch (_e) { /* no toast */ } };
    const ask = deps.confirm || confirmDialog;
    if (toggle) {
        refreshHistoryControlsRow(doc, storage);
        if (!toggle.dataset.bound) {
            toggle.dataset.bound = '1';
            toggle.addEventListener('change', async () => {
                const wanted = toggle.checked;
                let ok = false;
                try { ok = (await app.history?.setPaused?.(wanted)) === true; } catch (_e) { ok = false; }
                if (!ok) {
                    refreshHistoryControlsRow(doc, storage);   /* put the switch back to what is really stored */
                    toast('That could not be changed just now, so it was left as it was. Please try again in a moment.', 'warning', 5000);
                    return;
                }
                toast(wanted ? 'History paused' : 'History resumed', 'info', 2000);
            });
        }
    }
    if (clearBtn && !clearBtn.dataset.bound) {
        clearBtn.dataset.bound = '1';
        clearBtn.addEventListener('click', async () => {
            const yes = await ask({
                title: 'Clear your viewing history?',
                body: 'Your Recently Viewed list is emptied on this device and on your account. Song totals are not affected.',
                confirmLabel: 'Clear history',
            });
            if (!yes) return;
            let done = false;
            try { done = (await app.history?.clearAll?.()) === true; } catch (_e) { done = false; }
            doc.getElementById('recent-songs-section')?.remove();
            toast(done
                ? 'History cleared'
                : 'History cleared here. It will be cleared on your account when you are back online.', done ? 'info' : 'warning', done ? 2000 : 5000);
        });
    }
}
