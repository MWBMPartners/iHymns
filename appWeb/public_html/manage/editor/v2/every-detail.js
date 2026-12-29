/* ==========================================================================
 *  every-detail.js — the "Every detail" download of the ticked songs (#1601, D-174)
 *
 *  ELI5: one file holding everything about each ticked song. The songs come
 *  from the server's export read (export-check.js with `details`), which has
 *  already left out what this account may not have; this file only names and
 *  writes it. The file is for keeping: the editor does not import it.
 *
 *  The names follow the shared export-filename convention (#883), as the old
 *  editor's bulk download did.
 *
 *  Copyright (c) 2026 iHymns. All rights reserved.
 * ========================================================================== */

import { songExportFilename, songbookExportFilename } from '../../../js/modules/export-filename.js';

/**
 * PURE: the file's name and text.
 * @param {object[]} songs     what the server sent
 * @param {object[]} allSongs  the sidebar's songs (for number padding)
 * @param {object[]} songbooks the sidebar's songbooks ({abbr, name})
 * @param {string}   today     YYYY-MM-DD, for a mixed selection
 */
export function everyDetailFile(songs, allSongs, songbooks, today) {
    const abbr = songs[0] ? songs[0].songbook : '';
    let base = 'songs-export-' + today;
    if (songs.length === 1) {
        base = songExportFilename(songs[0], (allSongs || []).filter((s) => s.songbook === abbr));
    } else if (abbr && songs.every((s) => s.songbook === abbr)) {
        const book = (songbooks || []).find((b) => b.abbr === abbr);
        base = songbookExportFilename({ id: abbr, name: (book && book.name) || songs[0].songbookName || abbr });
    }
    return { filename: base + '.json', text: JSON.stringify({ songs: songs }, null, 2) };
}

/** Hand the file to the browser. */
export function downloadEveryDetail(file) {
    const url = URL.createObjectURL(new Blob([file.text], { type: 'application/json' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = file.filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
