/**
 * iHymns — Content scope watcher (#2280, D-017)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: when the public-domain rule is on, the server tells the app which of two kinds of
 * viewer it is talking to: 'public-domain' (sees only confirmed public-domain songs) or
 * 'licensed' (sees everything). If that answer CHANGES (someone signs in, signs out, or a
 * licence is lost), whatever songs this browser saved for offline use were fetched for the
 * OTHER kind of viewer. A licensed viewer's copies must not stay on a device that now belongs
 * to an unlicensed one (the rule would be broken by a cache), and the other way round the
 * saved copies just show too little. So on any change the service worker's song caches are
 * emptied and the next page load refetches what this viewer may see.
 *
 * The server only sends `contentScope` while the rule is on for the channel; when it is
 * absent nothing is remembered or cleared (the rule is off, so there is nothing to protect).
 *
 * @see appWeb/public_html/service-worker.js.php  the CLEAR_SONG_CACHES handler
 * @see docs/plans/public-domain-store-gating-2280.md  section 5, part 4
 */

import { STORAGE_CONTENT_SCOPE } from '../constants.js';

/** The only two words the server sends. Anything else is ignored (never trusted as a value). */
export const CONTENT_SCOPES = Object.freeze(['public-domain', 'licensed']);

/**
 * Pure decision: should the song caches be emptied?
 * @param {?string} previous what this browser last saw (or null/'' if never)
 * @param {*}       next     what the server just said (a word, or undefined when the rule is off)
 * @returns {'clear'|'remember'|'none'}
 */
export function decideScopeChange(previous, next) {
    if (typeof next !== 'string' || !CONTENT_SCOPES.includes(next)) return 'none';
    if (!previous || !CONTENT_SCOPES.includes(previous)) return 'remember';   // first sighting: note it, nothing was cached under a different scope
    return previous === next ? 'none' : 'clear';
}

/** Ask the service worker to drop every song-bearing cache. Best effort, never throws. */
export function clearSongCaches(sw = (typeof navigator !== 'undefined' ? navigator.serviceWorker : undefined)) {
    try { sw?.controller?.postMessage({ type: 'CLEAR_SONG_CACHES' }); } catch { /* best effort */ }
}

/**
 * Call with the `contentScope` field of an app_status / auth_me answer.
 * @returns {'clear'|'remember'|'none'} what was decided (for tests)
 */
export function observeContentScope(next, storage = (typeof localStorage !== 'undefined' ? localStorage : null),
                                    sw = (typeof navigator !== 'undefined' ? navigator.serviceWorker : undefined)) {
    let previous = null;
    try { previous = storage ? storage.getItem(STORAGE_CONTENT_SCOPE) : null; } catch { /* blocked storage */ }
    const decision = decideScopeChange(previous, next);
    if (decision === 'clear') clearSongCaches(sw);
    if (decision !== 'none') {
        try { storage?.setItem(STORAGE_CONTENT_SCOPE, next); } catch { /* blocked storage */ }
    }
    return decision;
}

/**
 * Sign-out: whoever signs in next on this browser may be a different kind of viewer, so if the
 * last scope seen was 'licensed' the song caches go too. Always forgets the remembered scope.
 */
export function onSignOutContentScope(storage = (typeof localStorage !== 'undefined' ? localStorage : null),
                                      sw = (typeof navigator !== 'undefined' ? navigator.serviceWorker : undefined)) {
    let previous = null;
    try { previous = storage ? storage.getItem(STORAGE_CONTENT_SCOPE) : null; } catch { /* blocked storage */ }
    if (previous === 'licensed') clearSongCaches(sw);
    try { storage?.removeItem(STORAGE_CONTENT_SCOPE); } catch { /* blocked storage */ }
}
