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

function linesPerSlide() {
    try {
        const v = parseInt(window.localStorage.getItem('ihymns_export_lines_per_slide'), 10);
        return (!isNaN(v) && v > 0) ? Math.min(v, 20) : 0;
    } catch (_e) { return 0; }
}

/**
 * Export songbook `abbr` in `key`. Returns false when the person declined the
 * large-export question; throws (with .status) on a failure.
 */
export async function exportWholeSongbook({ api, abbr, name, key, songCount, toast }) {
    if (!(await confirmLargeExport(songCount))) { return false; }
    const lines = linesPerSlide();
    if (key === 'easyWorship') {
        /* #2439 — a plain download cannot show a refusal, so ask first. */
        if (!(await askBeforeServerFile({ abbr: abbr }))) { return false; }
        const a = document.createElement('a');
        a.href = '/manage/editor/api2?action=easyworship_export&abbr=' + encodeURIComponent(abbr)
            + '&maxLinesPerSlide=' + encodeURIComponent(String(lines));
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        return true;
    }
    if (key === 'ihymns') {
        await downloadIHymnsExport(api, { abbr: abbr }, toast,
            songbookExportFilename({ name: name, abbreviation: abbr }) + '.ihymns.json');
        return true;
    }
    const data = await api.songbookExport(abbr);
    const result = await buildSongbookExport(data, abbr, key, lines, songCount > 0 ? songCount : NaN, { songbookName: name, songbookAbbr: abbr });
    if (result && key === 'proPresenter7') { toast(window.iHymnsProPresenter.howToOpen || '', 'info'); }
    return true;
}
