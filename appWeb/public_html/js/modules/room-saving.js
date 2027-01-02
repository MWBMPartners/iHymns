/**
 * iHymns — may songs be kept on this device while following a service? (#2613, D-266)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: following a church's live service can open songs that this person could not otherwise see. Nothing from
 * that may be saved on their device. The server says which is the case with each answer, and the page asks here
 * before it saves, downloads or remembers anything.
 *
 * Detail: the "room pass" is the cookie ihymns_sf_presence_token. While a pass is held the server adds
 * `X-iHymns-Keep: yes|no` to its answers (includes/room_keep.php). apiFetch() hands every same-origin answer to
 * noteKeepAnswer(). An answer counts only for the pass that was held when its request started, so a slow answer
 * from before joining or after leaving cannot speak for the new state. Refusing to save never deletes anything:
 * songs saved earlier stay. The service worker applies the same header itself (swMayKeep()), so a page that
 * forgets to ask still stores nothing.
 *
 * Keep this module free of imports from utils/api-client.js: api-client.js imports it.
 *
 * @see docs/plans/web-follow-service-saving-2613.md
 */

import { readPresenceCookie } from '../utils/presence-identity.js';

/** What a person is told when saving is refused. */
export const ROOM_SAVING_MESSAGE = 'Songs can\'t be saved on this device while you follow a service. Songs you saved earlier are still here.';

/** The last yes/no the server gave, and the pass it was given for. */
let answered = null;

/**
 * Remember what an answer said about keeping. Never throws.
 *
 * @param {?string} passAtStart the room pass held when the request was made
 * @param {Response} response
 */
export function noteKeepAnswer(passAtStart, response) {
    if (!passAtStart || passAtStart !== readPresenceCookie()) return;
    let keep = null;
    try { keep = response?.headers?.get('X-iHymns-Keep'); } catch (_e) { return; }
    if (keep === 'yes' || keep === 'no') answered = { pass: passAtStart, keep };
}

/**
 * With no room pass: yes. With one: only when the server's last answer for that pass was "yes"; when it is not
 * known yet the answer is no, which at worst means trying again a moment later.
 *
 * @returns {boolean}
 */
export function mayKeepSongs() {
    const pass = readPresenceCookie();
    return !pass || (answered?.pass === pass && answered.keep === 'yes');
}
