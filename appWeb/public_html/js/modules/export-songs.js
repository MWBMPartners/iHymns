/* ==========================================================================
 *  export-songs.js — gets the songs for an export or a printout (#2439, D-150).
 *
 *  ELI5: a file or printout may only hold songs the person is allowed to have,
 *  so the songs must come from `POST /api?action=song_export`, which checks
 *  that. Never build a file from the reading copy (`song_data`) or from songs
 *  saved for offline use.
 *
 *  The server takes at most 50 ids at a time (EXPORT_MAX_SONGS_PER_REQUEST in
 *  includes/export_scope.php), so longer lists are asked for in pieces.
 *
 *  Copyright (c) 2026 iHymns. All rights reserved.
 * ========================================================================== */

import { apiFetch } from '../utils/api-client.js';

/** Must match EXPORT_MAX_SONGS_PER_REQUEST (tests/test-export-left-out.js checks). */
export const EXPORT_SONGS_PER_REQUEST = 50;

/**
 * @param {string[]} ids      song ids, in the order wanted (repeats kept)
 * @param {string}  [include] optional extra blocks, as for song_data
 * @returns {Promise<{songs:object[], leftOut:{count:number, songs:Array}}>}
 *   Rejects (with `.status` on an HTTP failure) rather than return a part answer.
 */
export async function fetchSongsForExport(ids, include) {
    const songs = [];
    const left = [];
    for (let at = 0; at < ids.length; at += EXPORT_SONGS_PER_REQUEST) {
        const body = { ids: ids.slice(at, at + EXPORT_SONGS_PER_REQUEST) };
        if (include) { body.include = include; }
        const r = await apiFetch('/api?action=song_export', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body),
        });
        if (!r.ok) {
            const err = new Error('HTTP ' + r.status);
            err.status = r.status;
            throw err;
        }
        const data = await r.json();
        if (!data || !Array.isArray(data.songs)) { throw new Error('bad export reply'); }
        songs.push(...data.songs);
        if (data.leftOut && Array.isArray(data.leftOut.songs)) { left.push(...data.leftOut.songs); }
    }
    return { songs: songs, leftOut: { count: left.length, songs: left } };
}

/** The words for "no connection", or '' when being offline is not the reason. */
export function exportOfflineMessage() {
    return (typeof navigator !== 'undefined' && navigator.onLine === false)
        ? 'You need to be online to export or print.'
        : '';
}
