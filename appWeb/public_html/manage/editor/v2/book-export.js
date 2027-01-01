/* ==========================================================================
 *  book-export.js — Song Editor v2: export a whole songbook (#1601, D-144)
 *
 *  Uses the editor's own STAFF bundle (api2 songbook_export) and then the same
 *  builder the public songbook page uses (export-ui.js buildSongbookExport), so
 *  there is no second copy of any format. iHymns JSON and EasyWorship are built
 *  by the server. It exports the SAVED songs.
 * ========================================================================== */

import { confirmLargeExport, buildSongbookExport } from '../../../js/modules/export-ui.js';
import { songbookExportFilename } from '../../../js/modules/export-filename.js';
import { downloadIHymnsExport, experimentalLabel } from './export.js';
import { askBeforeServerFile } from './export-check.js';   // #2439
import { slideLinesNote } from '../../../js/modules/slide-lines-control.js';   // #2569

/** [value, label] — the client-built formats come from the registry, never a second list of names. */
export function bookExportFormats() {
    const fmt = window.iHymnsFormatExport || {};
    const pretty = (k) => k.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/^./, (c) => c.toUpperCase());
    const list = Object.keys(fmt)
        .filter((k) => k !== '_internal' && fmt[k] && typeof fmt[k].exportSongbook === 'function')
        .map((k) => [k, experimentalLabel(pretty(k), k)]);
    if (window.iHymnsProPresenter) { list.unshift(['proPresenter7', 'Pro Presenter 7 (Experimental)']); }
    list.push(['easyWorship', experimentalLabel('Easy Worship', 'easyWorship')]);
    list.push(['ihymns', 'iHymns JSON']);
    return list;
}

/**
 * Export songbook `abbr` in `key`. Returns false when the person declined the
 * large-export question; throws (with .status) on a failure.
 */
export async function exportWholeSongbook({ api, abbr, name, key, songCount, toast, slides }) {
    if (!(await confirmLargeExport(songCount))) { return false; }
    /* The answer of slideLinesFor(), from the box in the modal (#2569). */
    const lines = slides ? slides.lines : 0;
    const slideLeftover = slides ? slides.leftover : 'strict';
    const note = slides ? slideLinesNote(key, slides) : '';
    if (key === 'easyWorship') {
        /* #2439 — a plain download cannot show a refusal, so ask first. */
        if (!(await askBeforeServerFile({ abbr: abbr }))) { return false; }
        const a = document.createElement('a');
        a.href = '/manage/editor/api2?action=easyworship_export&abbr=' + encodeURIComponent(abbr)
            + '&maxLinesPerSlide=' + encodeURIComponent(String(lines))
            + '&slideLeftover=' + encodeURIComponent(slideLeftover);
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        if (note) { toast(note, 'info'); }
        return true;
    }
    if (key === 'ihymns') {
        await downloadIHymnsExport(api, { abbr: abbr }, toast,
            songbookExportFilename({ name: name, abbreviation: abbr }) + '.ihymns.json');
        return true;
    }
    const data = await api.songbookExport(abbr);
    const result = await buildSongbookExport(data, abbr, key, lines, songCount > 0 ? songCount : NaN, { songbookName: name, songbookAbbr: abbr, slideLeftover });
    const how = result && key === 'proPresenter7' ? window.iHymnsProPresenter.howToOpen || '' : '';
    const said = [result ? note : '', how].filter(Boolean).join(' ');
    if (said) { toast(said, 'info'); }
    return true;
}
