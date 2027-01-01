/* ==========================================================================
 *  collection-export.js — the Export pop-up on the Collections page (#2570)
 *
 *  ELI5: send a whole Collection to a presentation program. It asks the server
 *  which songs are in the Collection and which of them you may export, shows
 *  anything it has to leave out, then makes one file.
 *
 *  Nothing here reads songs, checks licences or builds a format for itself:
 *  the list comes from `admin_catalogue_songs`, the songs from the export
 *  check (`exportSongsFor`), and the files from the same builders the songbook
 *  export, set lists and the editors use. One pop-up serves every row of
 *  /manage/catalogues.
 *
 *  The Export button is never `disabled` while it works: that would drop keyboard
 *  focus to the page behind the pop-up. It says so with `aria-disabled` instead.
 *
 *  Closing the pop-up part way means no file is saved. While a file is being
 *  built in the browser the pop-up cannot be closed, because the builders save
 *  the file themselves and cannot be stopped half way.
 *
 *  Copyright (c) 2026 iHymns. All rights reserved.
 *  Dialog events: https://getbootstrap.com/docs/5.3/components/modal/#events
 * ========================================================================== */

import { apiFetch } from '../utils/api-client.js';
import { buildSongbookExport, confirmLargeExport, loadPP7 } from './export-ui.js';
import { showLeftOut } from './export-left-out.js';
import { mountSlideLines, slideLinesFor, slideLinesNote } from './slide-lines-control.js';
import { mountPp7Options } from './pp7-options.js';
import { exportSongsFor } from '../../manage/editor/v2/export-check.js';

/** The one entry that is not a single exporter key: a ProPresenter playlist. */
const PLAYLIST = 'proPresenter7Playlist';

/** The words for a failure, chosen by HTTP status only (rule #35). */
export function collectionExportFailure(err) {
    const status = (err && typeof err.status === 'number') ? err.status : 0;
    if (status === 401) { return 'You are signed out. Sign in again, then export.'; }
    if (status === 403) { return 'You don’t have permission to export this Collection. If you have been signed out, sign in again.'; }
    if (status === 404) { return 'That Collection could not be found. Reload the page.'; }
    if (status === 429) { return 'Please wait a moment and try again.'; }
    return 'We couldn’t create that file. Please try again.';
}

/** Hand a file we already hold to the browser to save. */
function saveFile(blob, name) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** The server's answer, or an error carrying its status. */
async function get(D, url) {
    const res = await D.fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) {
        const err = new Error('HTTP ' + res.status);
        err.status = res.status;
        throw err;
    }
    return res;
}

const songs_ = (n) => n.toLocaleString() + (n === 1 ? ' song' : ' songs');

/**
 * Make one Collection into one file.
 *
 * @param {{id:string, title:string}} collection
 * @param {string} format   the value picked in the Format list
 * @param {Element} options the box holding "Lines per slide"
 * @param {object} D        the things it calls (see initCollectionExport)
 * @param {object} ui       progress(text), stopped() → closed part way?, building()
 * @returns {Promise<{message:string, kind:string}|null>} null = nothing was made and nothing more to say
 * @throws when there is no file and the person needs telling (`err.plain` or `err.status`)
 */
export async function runCollectionExport(collection, format, options, D, ui) {
    ui.progress('Getting the list of songs…');
    const list = await (await get(D, '/api?action=admin_catalogue_songs&id=' + encodeURIComponent(collection.id))).json();
    if (ui.stopped()) { return null; }
    const ids = ((list && list.songs) || []).map((s) => String(s.id));
    if (!ids.length) {
        const err = new Error('empty');
        err.plain = 'This Collection has no songs to export.';
        throw err;
    }
    if (!(await D.confirmLargeExport(ids.length, 'collection')) || ui.stopped()) { return null; }

    ui.progress('Checking songs… 0 of ' + ids.length.toLocaleString());
    const checked = await D.exportSongsFor(ids, {
        onProgress: (done, total) => {
            if (!ui.stopped()) { ui.progress('Checking songs… ' + done.toLocaleString() + ' of ' + total.toLocaleString()); }
        },
    });
    if (ui.stopped()) { return null; }
    const songs = checked.songs;
    if (checked.leftOut.count) {
        const titles = {};
        list.songs.forEach((s) => { titles[s.id] = s.title; });
        ui.progress('');
        if (!(await D.showLeftOut(checked.leftOut, { total: ids.length, kept: songs.length, titles })) || ui.stopped()) {
            return null;
        }
    }
    if (!songs.length) { throw new Error('no songs to export'); }

    const slides = await D.slideLinesFor(options);
    if (ui.stopped()) { return null; }
    const noteKey = format === PLAYLIST ? 'proPresenter7' : format;
    const note = D.slideLinesNote(noteKey, slides);
    let made = songs.length;
    let kind = 'success';
    let extra = '';

    if (format === 'easyWorship') {
        /* Built by the server from its own list. Fetched, not opened as a
           link, so a refusal shows in the pop-up instead of replacing the page. */
        ui.progress('Making the file…');
        const res = await get(D, '/manage/editor/api2?action=easyworship_export&catalogue_id=' + encodeURIComponent(collection.id)
            + '&maxLinesPerSlide=' + encodeURIComponent(String(slides.lines))
            + '&slideLeftover=' + encodeURIComponent(slides.leftover));
        const blob = await res.blob();
        if (ui.stopped()) { return null; }
        const name = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
        D.saveFile(blob, name ? name[1] : 'EasyWorship Songs.db');
        const count = parseInt(res.headers.get('X-Song-Count'), 10);
        if (count < songs.length) {
            made = count;
            kind = 'warning';
            extra = songs_(songs.length - count) + ' could not be added to the file.';
        }
    } else if (format === PLAYLIST) {
        ui.progress('Making the file…');
        await D.loadPP7();
        if (ui.stopped()) { return null; }
        ui.building();
        const result = await D.proPresenter().exportSetlistAsProplaylist(
            { name: collection.title, songs: songs.map((s) => ({ id: s.id })) },
            songs,
            { linesPerSlide: slides.lines, slideLeftover: slides.leftover },
        );
        const skipped = (result && result.skipped && result.skipped.length) || 0;
        if (skipped) {
            made -= skipped;
            kind = 'warning';
            extra = songs_(skipped) + ' could not be added to the file.';
        }
    } else {
        ui.progress('Making the file…');
        ui.building();
        const data = { songs: songs, songbook: { name: collection.title } };
        const built = await D.buildSongbookExport(data, '', format, slides.lines, songs.length, {
            slideLeftover: slides.leftover,
            onProgress: (done, total) => ui.progress('Making the file… ' + done.toLocaleString() + ' of ' + total.toLocaleString()),
        });
        if (!built) { return null; }
    }

    const howToOpen = noteKey === 'proPresenter7' ? ((D.proPresenter() && D.proPresenter().howToOpen) || '') : '';
    return {
        kind: kind,
        message: [
            'Downloaded “' + collection.title + '” (' + songs_(made) + ').',
            extra, note, howToOpen,
        ].filter(Boolean).join(' '),
    };
}

/**
 * Wire the one pop-up. Each row's button opens it (`data-bs-toggle="modal"`)
 * and says which Collection it is for in its `data-collection-*` attributes.
 *
 * @param {Element|null} modal  #cat-export
 * @param {object} [overrides]  stand-ins for the things it calls (tests)
 */
export function initCollectionExport(modal, overrides) {
    if (!modal || modal.dataset.wired === '1') { return; }
    modal.dataset.wired = '1';
    const D = Object.assign({
        fetch: apiFetch,
        exportSongsFor, showLeftOut, confirmLargeExport, buildSongbookExport, loadPP7,
        mountSlideLines, mountPp7Options, slideLinesFor, slideLinesNote, saveFile,
        proPresenter: () => window.iHymnsProPresenter,
        toast: (message, type, duration) => window.iHymnsToast && window.iHymnsToast.show(message, type, duration),
    }, overrides || {});

    const part = (name) => modal.querySelector('[data-export-part="' + name + '"]');
    const title = part('title');
    const format = part('format');
    const options = part('options');
    const progress = part('progress');
    const error = part('error');
    const go = part('go');
    const closers = [part('cancel'), part('close')];

    D.mountSlideLines(options);
    D.mountPp7Options(options, { showFor: { select: format, value: ['proPresenter7', PLAYLIST] } });

    let collection = null;
    /* Goes up each time the pop-up closes, so work started before then stops. */
    let run = 0;
    let building = false;

    /* The row button that opened it, and whether it has since been put back. */
    let opener = null;
    let putBack = false;

    /* Looks and reads as off, but keeps keyboard focus (`.disabled` is Bootstrap's look). */
    const setOff = (button, off) => {
        button.classList.toggle('disabled', off);
        if (off) { button.setAttribute('aria-disabled', 'true'); } else { button.removeAttribute('aria-disabled'); }
    };
    const busy = (working, locked) => {
        building = locked;
        setOff(go, working);
        format.disabled = working;
        /* A <fieldset>, so this turns off every choice in it, the Album box's "Change" too. */
        options.disabled = working;
        closers.forEach((button) => setOff(button, locked));
    };

    modal.addEventListener('show.bs.modal', (event) => {
        const from = event.relatedTarget;
        /* Shown again by script, with no button: a pop-up of its own (the ProPresenter
           Album box) had put it away. It is still for the same Collection. */
        if (!from && collection) { putBack = true; return; }
        opener = from || null;
        putBack = false;
        collection = from ? { id: from.dataset.collectionId, title: from.dataset.collectionTitle } : null;
        title.textContent = collection ? 'Export “' + collection.title + '”' : 'Export';
        progress.textContent = '';
        error.textContent = '';
        error.hidden = true;
        busy(false, false);
    });
    modal.addEventListener('hide.bs.modal', (event) => {
        if (building) { event.preventDefault(); }
    });
    modal.addEventListener('hidden.bs.modal', () => {
        run++;
        busy(false, false);
        /* Bootstrap hands focus back to the row's button only the first time it closes. */
        if (putBack) { opener?.focus(); }
    });

    go.addEventListener('click', async () => {
        if (!collection || go.getAttribute('aria-disabled') === 'true') { return; }
        /* A mouse click does not focus a button in every browser; questions give focus back here. */
        go.focus();
        const mine = run;
        const stopped = () => mine !== run;
        const ui = {
            stopped: stopped,
            progress: (text) => { if (!stopped()) { progress.textContent = text; } },
            building: () => busy(true, true),
        };
        error.textContent = '';
        error.hidden = true;
        busy(true, false);
        try {
            const done = await runCollectionExport(collection, format.value, options, D, ui);
            if (stopped()) { return; }
            busy(false, false);
            progress.textContent = '';
            if (done) {
                D.toast(done.message, done.kind, 8000);
                part('cancel').click();   /* closes the pop-up (data-bs-dismiss) */
            } else {
                go.focus();
            }
        } catch (err) {
            if (stopped()) { return; }
            console.error('[Export] Collection export failed:', err);
            busy(false, false);
            progress.textContent = '';
            error.textContent = (err && err.plain) || collectionExportFailure(err);
            error.hidden = false;
            go.focus();
        }
    });
}
