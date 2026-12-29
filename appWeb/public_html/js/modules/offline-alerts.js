/**
 * iHymns - the two offline-download switches: "Tell me when it finishes" and the progress card (#2416 W4)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two optional switches sit beside the downloads in Settings. Both start OFF.
 *   1. "Tell me when a download finishes": the browser shows a short notice when a songbook has finished saving and iHymns
 *      is not on screen. The browser's own permission question appears ONLY when the person turns this on, never earlier.
 *   2. "Let iHymns update the download card on my phone's Lock Screen": used by the iPhone and iPad app. The website only
 *      stores the choice; it sends nothing.
 * This file reads and saves the two switches, asks for permission at the right moment, and tells the service worker (which
 * cannot read the page's storage) what the person chose.
 *
 * Detail: both follow the ACCOUNT through the settings registry (offline.finishAlert, offline.progressPush), not the
 * cross-site cookie. Turning the first on without permission, or where the browser has no notifications, leaves it OFF and
 * says why in plain words. Everything the browser provides is passed in, so Node can test the rules.
 *
 * @see docs/decisions/128-offline-download-answers-mobile-data-cancel-live-card-push-alert.md  answers 4 and 5
 * @see https://developer.mozilla.org/docs/Web/API/Notification/requestPermission_static
 */

import { STORAGE_OFFLINE_FINISH_ALERT, STORAGE_OFFLINE_PROGRESS_PUSH } from '../constants.js';

/** A switch is on only when the stored text is exactly 'true'. Anything else, or blocked storage, is off. */
export function readSwitch(key, storage) {
    try { return !!storage && storage.getItem(key) === 'true'; } catch { return false; }
}

/** Both switches, as the service worker wants them. */
export function readOfflineSwitches(storage) {
    return {
        finishAlert: readSwitch(STORAGE_OFFLINE_FINISH_ALERT, storage),
        progressPush: readSwitch(STORAGE_OFFLINE_PROGRESS_PUSH, storage),
    };
}

/** Save a switch. Off removes the key (the registry default), on stores 'true'. Returns whether it was stored. */
export function writeSwitch(key, on, storage) {
    try {
        if (on) storage.setItem(key, 'true'); else storage.removeItem(key);
        return true;
    } catch { return false; }
}

/**
 * Can this browser show a notice at all?
 * @param {?object} notification the browser's Notification, or null/undefined
 */
export function notificationsSupported(notification) {
    return !!notification && typeof notification.requestPermission === 'function';
}

/**
 * The person turned "Tell me when it finishes" on. Ask the browser (only now), and answer whether the switch may stay on.
 * @returns {Promise<{on:boolean, reason:?('unsupported'|'denied'|'dismissed')}>}
 */
export async function askToTurnFinishAlertOn(notification) {
    if (!notificationsSupported(notification)) return { on: false, reason: 'unsupported' };
    if (notification.permission === 'granted') return { on: true, reason: null };
    if (notification.permission === 'denied') return { on: false, reason: 'denied' };
    let answer = 'default';
    try { answer = await notification.requestPermission(); } catch { answer = 'default'; }
    if (answer === 'granted') return { on: true, reason: null };
    return { on: false, reason: answer === 'denied' ? 'denied' : 'dismissed' };
}

/** Plain-words reason a switch could not stay on. */
export function finishAlertRefusal(reason) {
    switch (reason) {
        case 'unsupported': return 'This browser cannot show notices, so this cannot be turned on here.';
        case 'denied': return 'Notices are blocked for this site in your browser settings. Allow them there, then try again.';
        default: return 'The notice was not allowed, so this stays off.';
    }
}

/**
 * Wire the two switches on the Settings page.
 * @param {Document} doc
 * @param {{storage:Storage, notification:?object, syncStorage:?function, tellWorker:?function}} deps
 *   syncStorage(key) tells the account sync a value changed; tellWorker() passes the choices to the service worker.
 */
export function wireOfflineSwitches(doc, deps) {
    const { storage, notification, syncStorage, tellWorker } = deps;
    const alertBox = doc.getElementById('setting-offline-finish-alert');
    const alertNote = doc.getElementById('setting-offline-finish-alert-note');
    const pushBox = doc.getElementById('setting-offline-progress-push');

    const saved = (key, on) => {
        const stored = writeSwitch(key, on, storage);
        try { if (syncStorage) syncStorage(key); } catch { /* the sync is best effort */ }
        try { if (tellWorker) tellWorker(); } catch { /* the worker may not be running yet */ }
        return stored;
    };
    const say = (text) => { if (alertNote) alertNote.textContent = text || ''; };

    if (alertBox) {
        /* A switch that is on in the account but where THIS browser has not given permission (blocked, or never asked: a second
           device) is shown OFF, with a note, and left stored: the person decides. Turning it on here asks. */
        const supported = notificationsSupported(notification);
        const allowed = supported && notification.permission === 'granted';
        const wasOn = readSwitch(STORAGE_OFFLINE_FINISH_ALERT, storage);
        alertBox.checked = wasOn && allowed;
        if (wasOn && supported && !allowed) say('This is on for your account but needs permission on this device. Turn it on here to allow notices.');
        if (!supported) {
            alertBox.disabled = true;
            say(finishAlertRefusal('unsupported'));
        }
        alertBox.addEventListener('change', async () => {
            say('');
            if (!alertBox.checked) { saved(STORAGE_OFFLINE_FINISH_ALERT, false); return; }
            const result = await askToTurnFinishAlertOn(notification);
            if (!result.on) { alertBox.checked = false; saved(STORAGE_OFFLINE_FINISH_ALERT, false); say(finishAlertRefusal(result.reason)); return; }
            saved(STORAGE_OFFLINE_FINISH_ALERT, true);
        });
    }
    if (pushBox) {
        pushBox.checked = readSwitch(STORAGE_OFFLINE_PROGRESS_PUSH, storage);
        pushBox.addEventListener('change', () => { saved(STORAGE_OFFLINE_PROGRESS_PUSH, pushBox.checked); });
    }
}
