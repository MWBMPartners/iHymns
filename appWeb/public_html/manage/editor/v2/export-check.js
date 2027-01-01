/* ==========================================================================
 *  export-check.js — asks the server before an editor makes a file (#2439 step 8)
 *
 *  ELI5: only admins may export every song. The editors build most files from
 *  what is already on screen, so before making one they ask the server which of
 *  those songs this person may export, show what has to be left out, take the
 *  music off a song whose words only are free, and take off the on-screen copy
 *  every other part the server says it removed.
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
        const err = new Error('Could not check which songs you may export (HTTP ' + res.status + '). Please try again.');
        err.status = res.status;   /* callers pick their wording by this, never by the sentence (#2570) */
        throw err;
    }
    return data;
}

/**
 * The songs for these ids, asked for in pieces the server accepts.
 * `onProgress(done, total)` is called after each piece (#2570).
 * @returns {Promise<{checked:boolean, songs:object[], leftOut:{count:number, songs:Array}, wordsOnly:string[], musicKeys:string[], restricted:object}>}
 */
export async function exportSongsFor(ids, { details = false, onProgress } = {}) {
    const out = { checked: false, songs: [], leftOut: { count: 0, songs: [] }, wordsOnly: [], musicKeys: [], restricted: {} };
    let at = 0;
    do {
        const data = await askExportCheck(Object.assign({ ids: ids.slice(at, at + CHECK_SONGS_PER_REQUEST) }, details ? { details: true } : {}));
        out.checked = data.checked === true;
        out.songs.push(...(data.songs || []));
        out.leftOut.songs.push(...((data.leftOut && data.leftOut.songs) || []));
        out.wordsOnly.push(...(data.wordsOnly || []));
        out.musicKeys = data.musicKeys || out.musicKeys;
        Object.assign(out.restricted, data.restricted || {});
        at += CHECK_SONGS_PER_REQUEST;
        if (typeof onProgress === 'function') { onProgress(Math.min(at, ids.length), ids.length); }
    } while (at < ids.length);
    out.leftOut.count = out.leftOut.songs.length;
    return out;
}

/** The empty value of the same kind. */
function blank(v) {
    return Array.isArray(v) ? [] : (typeof v === 'boolean' ? false : (typeof v === 'string' ? '' : null));
}

/** What the server calls a part, and the names the editors' copies give it. */
const SCREEN_KEYS = {
    translations: ['translations', 'lineTranslations'],
    annotations: ['annotations', 'lineAnnotations'],
    tune: ['tune', 'tuneName', 'tuneId', 'tuneMeter'],
};

/**
 * A copy of an on-screen song without the parts the server says it took off (`restricted`, e.g.
 * 'translations' or 'components.chords'). A part the server only trimmed (some files, not all) is
 * taken from the server's copy.
 */
function withoutRestricted(song, serverSong, parts) {
    const copy = Object.assign({}, song);
    (parts || []).forEach((part) => {
        const [key, child] = part.split('.');
        if (child) {
            if (Array.isArray(copy.components)) {
                copy.components = copy.components.map((c) => Object.assign({}, c, { [child]: null }));
            }
            return;
        }
        (SCREEN_KEYS[key] || [key]).forEach((name) => {
            if (!(name in copy)) { return; }
            const theirs = serverSong ? serverSong[name] : undefined;
            const kept = Array.isArray(theirs) ? theirs.length > 0 : Boolean(theirs);
            copy[name] = kept ? theirs : blank(copy[name]);
        });
    });
    return copy;
}

/** A copy of an on-screen song with its music taken off (the server names which fields that is). */
export function withoutMusic(song, musicKeys) {
    const copy = Object.assign({}, song);
    (musicKeys || []).forEach((key) => {
        if (!(key in copy)) { return; }
        copy[key] = blank(copy[key]);
    });
    if (Array.isArray(copy.components)) {
        copy.components = copy.components.map((c) => Object.assign({}, c, { chords: null }));
    }
    return copy;
}

/**
 * The on-screen song with what only the server knows as of now (#2296): the key, the book's name and
 * highest number (the width of the file name's number) and the tune's metre. They may have changed
 * since the screen loaded. A book or tune changed on screen and not saved keeps the screen's own.
 */
function withSavedDetails(song, saved) {
    if (!saved) { return song; }
    const copy = Object.assign({}, song);
    if (saved.songKey || 'songKey' in copy) { copy.songKey = saved.songKey || ''; }
    if ((saved.songbook || '') === (copy.songbook || '')) {
        if (saved.songbookName) { copy.songbookName = saved.songbookName; }
        if (saved.songbookMaxNumber) { copy.songbookMaxNumber = saved.songbookMaxNumber; }
        ['songbookDisplayAbbr', 'songbookPublisher', 'songbookYear'].forEach((key) => {
            if (saved[key] || key in copy) { copy[key] = saved[key] || ''; }   /* #2486 */
        });
    }
    if (saved.tuneMeter || 'tuneMeter' in copy) {
        copy.tuneMeter = (saved.tuneName || '') === (copy.tuneName || '') ? (saved.tuneMeter || '') : '';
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
    const theirs = {};
    r.songs.forEach((s) => { theirs[s.redirectedFrom || s.id] = s; });
    const fresh = (s) => withSavedDetails(s, theirs[String(s.id || '')]);
    if (!r.checked) {
        const refreshed = songs.map(fresh);
        return refreshed.every((s, i) => s === songs[i]) ? songs : refreshed;
    }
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
    return kept.map((s) => {
        const id = String(s.id);
        const trimmed = withoutRestricted(fresh(s), theirs[id], r.restricted[id]);
        return wordsOnly.has(id) ? withoutMusic(trimmed, r.musicKeys) : trimmed;
    });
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
