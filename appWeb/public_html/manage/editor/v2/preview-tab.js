/* ==========================================================================
 *  preview-tab.js — the v2 Song Editor "Preview" tab (#1200, #1601)
 *
 *  ELI5: shows the song the way it will be sung: the sections in the song's running order (a
 *  chorus sung three times appears three times), choruses indented, then writers and copyright.
 *
 *  Read-only, no writes, no API. Subscribes to the `song`, `components`, `credits` and
 *  `copyrightHolders` slices, so it stays live as the curator edits the other tabs. All curator
 *  text goes in with textContent, never innerHTML.
 *
 *  mountPreviewTab(container, { store }) -> teardown fn
 * ========================================================================== */

import { ihymnsCopyrightPreview } from './metadata-tab.js';

/**
 * The sections in the order they are sung (#161, #1601).
 * ELI5: the running order is a list of section positions, counting from 0; it may repeat one.
 * Positions that point at no section are skipped; if none of them point anywhere (or there is no
 * running order) the sections are shown as stored.
 * @param {object[]} components
 * @param {?string}  arrangementJson  tblSongs.ArrangementJson, as load_song ships it
 */
export function previewSections(components, arrangementJson) {
    const stored = (components || []).slice().sort((a, b) => (a.sortOrder || 0) - (b.sortOrder || 0));
    let order = null;
    try { order = JSON.parse(arrangementJson || 'null'); } catch (_e) { order = null; }
    if (!Array.isArray(order)) return stored;
    const sung = order.filter((i) => Number.isInteger(i) && i >= 0 && i < stored.length).map((i) => stored[i]);
    return sung.length ? sung : stored;
}

export function mountPreviewTab(container, opts) {
    const { store } = opts;

    function line(tag, className, text) {
        const el = document.createElement(tag);
        el.className = className;
        el.textContent = text;
        return el;
    }

    function render() {
        const song = store.get('song') || {};
        const comps = previewSections(store.get('components'), song.ArrangementJson);

        container.innerHTML = '';

        const head = document.createElement('div');
        head.className = 'mb-3';
        head.appendChild(line('h2', 'h4 mb-0', song.Title || '(untitled)'));
        if (song.Number || song.SongbookAbbr) {
            head.appendChild(line('div', 'text-muted small', [song.SongbookAbbr, song.Number].filter(Boolean).join(' · ')));
        }
        container.appendChild(head);

        if (!comps.length) {
            container.appendChild(line('p', 'text-muted', 'No sections yet — add some on the Structure tab.'));
            return;
        }

        comps.forEach((c) => {
            const block = document.createElement('div');
            /* Choruses are set in, so the eye finds them (as the old editor did). */
            block.className = (c.type === 'chorus' || c.type === 'refrain') ? 'mb-3 ps-4' : 'mb-3';

            /* #1907 Phase 5 — custom-first (rule #33): a curator-set component Label overrides
               the derived "Verse 1" heading here too, as on the other display sites (guard:
               test-component-label-sites.js). A refrain is headed "Chorus". */
            const type = c.type === 'refrain' ? 'chorus' : (c.type || 'verse');
            block.appendChild(line('div', 'fw-semibold text-uppercase small text-muted mb-1',
                (c.label && String(c.label).trim())
                    ? String(c.label).trim()
                    : type.replace(/^\w/, (ch) => ch.toUpperCase()) + (c.number ? ' ' + c.number : '')));

            const body = line('div', 'preview-lines', (Array.isArray(c.lines) ? c.lines : []).join('\n'));
            body.style.whiteSpace = 'pre-wrap';
            block.appendChild(body);

            container.appendChild(block);
        });

        /* Writers and copyright, as they will read under the words. */
        const writers = ((store.get('credits') || {}).writers || []).map((w) => w && w.name).filter(Boolean);
        if (writers.length) {
            container.appendChild(line('p', 'text-muted small mt-3 mb-1', 'Writers: ' + writers.join('; ')));
        }
        const holders = (store.get('copyrightHolders') || []).map((h) => h && h.name).filter(Boolean);
        const ticked = (v) => v === true || Number(v) === 1;
        const statement = ticked(song.LyricsPublicDomain) && ticked(song.MusicPublicDomain)
            ? 'Public domain'
            : ihymnsCopyrightPreview(song.CopyrightYears, holders.join(' / ') || song.CopyrightHolder, song.Copyright);
        if (statement) {
            container.appendChild(line('p', 'text-muted small mb-0', statement));
        }
    }

    const offs = ['song', 'components', 'credits', 'copyrightHolders'].map((key) => store.subscribe(key, render));
    render();

    return function teardown() {
        offs.forEach((off) => off());
        container.innerHTML = '';
    };
}
