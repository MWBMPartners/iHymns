/* ==========================================================================
 *  export-check.js — asks the server before an editor makes a file (#2439 step 8)
 *
 *  ELI5: only admins may export every song. The editors build most files from
 *  what is already on screen, so before making one they ask the server which of
 *  those songs this person may export, show what has to be left out, and take
 *  the music off a song whose words only are free.
 *
 *  The one question is `POST api2?action=export_songs`. When the server says it
 *  is not checking (an admin, or the export rule is off), the songs are used
 *  exactly as they were. A question that gets no proper answer throws, so no
 *  file is made. Used by both editors.
 *
 *  Copyright (c) 2026 iHymns. All rights reserved.
 * ========================================================================== */

import { showLeftOut } from '../../../js/modules/export-left-out.js';
import { isDraftId } from './draft-song.js';

const ENDPOINT = '/manage/editor/api2?action=export_songs';

/** The most songs one question may name (EXPORT_MAX_SONGS_PER_REQUEST in includes/export_scope.php). */
export const CHECK_SONGS_PER_REQUEST = 50;

/** One question to the server: `{ids:[…]}` or `{abbr:'…'}`. */
export async function askExportCheck(body) {
    const res = await fetch(ENDPOINT, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body),
    });
    let data = null;
    try { data = await res.json(); } catch (_e) { /* not JSON: refused below */ }
    if (!res.ok || !data || data.ok !== true) {
        throw new Error('Could not check which songs you may export (HTTP ' + res.status + '). Please try again.');
    }
    return data;
}

/**
 * The songs for these ids, asked for in pieces the server accepts.
 * @returns {Promise<{checked:boolean, songs:object[], leftOut:{count:number, songs:Array}, wordsOnly:string[], musicKeys:string[]}>}
 */
export async function exportSongsFor(ids) {
    const out = { checked: false, songs: [], leftOut: { count: 0, songs: [] }, wordsOnly: [], musicKeys: [] };
    let at = 0;
    do {
        const data = await askExportCheck({ ids: ids.slice(at, at + CHECK_SONGS_PER_REQUEST) });
        out.checked = data.checked === true;
        out.songs.push(...(data.songs || []));
        out.leftOut.songs.push(...((data.leftOut && data.leftOut.songs) || []));
        out.wordsOnly.push(...(data.wordsOnly || []));
        out.musicKeys = data.musicKeys || out.musicKeys;
        at += CHECK_SONGS_PER_REQUEST;
    } while (at < ids.length);
    out.leftOut.count = out.leftOut.songs.length;
    return out;
}

/** A copy of an on-screen song with its music taken off (the server names which fields that is). */
export function withoutMusic(song, musicKeys) {
    const copy = Object.assign({}, song);
    (musicKeys || []).forEach((key) => {
        if (!(key in copy)) { return; }
        const v = copy[key];
        copy[key] = Array.isArray(v) ? [] : (typeof v === 'boolean' ? false : (typeof v === 'string' ? '' : null));
    });
    if (Array.isArray(copy.components)) {
        copy.components = copy.components.map((c) => Object.assign({}, c, { chords: null }));
    }
    return copy;
}

/**
 * Which of these on-screen songs may go into a file, ready to use.
 * Returns null when nothing should be made (the person has been told why).
 */
export async function allowedScreenSongs(songs) {
    const ids = songs.map((s) => String(s.id || ''));
    const r = await exportSongsFor(ids.filter((id) => id !== '' && !isDraftId(id)));
    if (!r.checked) { return songs; }
    if (ids.some((id) => id === '' || isDraftId(id))) {
        throw new Error('Save this song first, then export it.');
    }
    const out = new Set(r.leftOut.songs.map((s) => s.id));
    const kept = songs.filter((s) => !out.has(String(s.id)));
    if (r.leftOut.count) {
        const titles = {};
        songs.forEach((s) => { titles[s.id] = s.title; });
        if (!(await showLeftOut(r.leftOut, { total: songs.length, kept: kept.length, titles: titles }))) { return null; }
    }
    const wordsOnly = new Set(r.wordsOnly);
    return kept.map((s) => (wordsOnly.has(String(s.id)) ? withoutMusic(s, r.musicKeys) : s));
}

/**
 * Before the server builds a file itself (EasyWorship is a plain download, so a refusal would replace the page):
 * say first what will be left out. `body` is `{ids:[id]}` or `{abbr}`. False = do not start the download.
 */
export async function askBeforeServerFile(body) {
    const r = await askExportCheck(body);
    if (!r.checked || !r.leftOut || !r.leftOut.count) { return true; }
    const kept = Number(r.kept) || 0;
    return showLeftOut(r.leftOut, { total: kept + r.leftOut.count, kept: kept });
}
