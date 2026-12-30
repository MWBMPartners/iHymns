/**
 * iHymns — the ProPresenter options panel (#2296 step 7)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the choices shown beside every ProPresenter button: "what comes before
 * the words", "look", and for the Album box a tick, a list of styles and what
 * it will say. Choose once; this device remembers.
 *
 * Detail: the one panel for the public song and songbook menus, the set list
 * and both editors. The lists and the saved value live in
 * manage/editor/pp7-looks.js (the Album styles and text in
 * pp7-album-text.js, #2486); the exporter reads the saved value itself, so no
 * screen has to pass it on. Lines per slide keeps its own control on each
 * screen, because every format uses it.
 */
/* Side effects only: sets window.iHymnsPP7Album and window.iHymnsPP7Looks. */
import '../../manage/editor/pp7-album-text.js';
import '../../manage/editor/pp7-looks.js';

/* Shown where there is no one song to preview (a songbook or set list). */
const EXAMPLE_SONG = { songbookName: 'Mission Praise', songbook: 'MP', number: 1008 };

/**
 * Add the panel to `parent`, once.
 * @param {Element|null} parent
 * @param {{before?: Element|null, showFor?: object, song?: () => object|null}} [where]
 *   song: the one song on this screen, for the Album preview
 * @returns {Element|null} the panel
 */
export function mountPp7Options(parent, where = {}) {
    const registry = window.iHymnsPP7Looks;
    if (!registry || !parent || typeof parent.insertBefore !== 'function') { return null; }
    const existing = parent.querySelector('.pp7-options');
    if (existing) { followFormat(existing, where.showFor); return existing; }

    const doc = parent.ownerDocument || document;
    const panel = doc.createElement(parent.tagName === 'UL' ? 'li' : 'div');
    panel.className = 'pp7-options px-3 py-1';
    /* A click inside a dropdown must not close it. */
    panel.addEventListener('click', (e) => e.stopPropagation());

    const saved = registry.read();
    const add = (text, choices, key) => {
        /* A wrapping <label> names the select without an id, which would
           repeat on /songbooks (one menu per tile). */
        const label = doc.createElement('label');
        label.className = 'd-block small mb-1';
        const caption = doc.createElement('span');
        caption.className = 'text-body-secondary d-block';
        caption.textContent = text;
        const select = doc.createElement('select');
        select.className = 'form-select form-select-sm w-auto pp7-option';
        select.dataset.pp7Option = key;
        choices.forEach((c) => {
            const option = doc.createElement('option');
            option.value = c.key;
            option.textContent = c.name;
            select.appendChild(option);
        });
        select.value = saved[key];
        select.addEventListener('change', () => registry.save({ [key]: select.value }));
        /* Another menu may have changed the choice since this one was built. */
        select.addEventListener('focus', () => { select.value = registry.read()[key]; });
        label.append(caption, select);
        panel.appendChild(label);
    };
    add('ProPresenter: before the words', registry.PRE_SLIDES, 'preSlideOrder');
    add('ProPresenter: look', registry.LOOKS, 'look');

    addAlbum(doc, panel, parent, where.song);

    parent.insertBefore(panel, where.before || null);
    if (where.showFor) {
        where.showFor.select.addEventListener('change', () => followFormat(panel, where.showFor));
        followFormat(panel, where.showFor);
    }
    return panel;
}

/* The Album box (#2486): a tick, the ready-made styles and what it will say.
   Without the two registries' Album half the box stays blank and nothing shows. */
function addAlbum(doc, panel, parent, currentSong) {
    const registry = window.iHymnsPP7Looks;
    const album = window.iHymnsPP7Album;
    if (!album || !registry.readAlbum) { return; }

    const tickLabel = doc.createElement('label');
    tickLabel.className = 'd-flex gap-2 align-items-start small mb-1';
    const tick = doc.createElement('input');
    tick.type = 'checkbox';
    tick.className = 'form-check-input pp7-option';
    tick.dataset.pp7Option = 'album';
    const tickText = doc.createElement('span');
    tickText.textContent = 'ProPresenter: fill in the Album box';
    tickLabel.append(tick, tickText);

    const styleLabel = doc.createElement('label');
    styleLabel.className = 'd-block small mb-1';
    const caption = doc.createElement('span');
    caption.className = 'text-body-secondary d-block';
    caption.textContent = 'Album style';
    const select = doc.createElement('select');
    select.className = 'form-select form-select-sm w-auto pp7-option';
    select.dataset.pp7Option = 'albumStyle';
    album.STYLES.forEach((s) => {
        const option = doc.createElement('option');
        option.value = s.key;
        option.textContent = s.name;
        select.appendChild(option);
    });
    select.value = album.STYLES[0].key;
    styleLabel.append(caption, select);

    const preview = doc.createElement('div');
    preview.className = 'pp7-album-preview small text-body-secondary mb-1 text-break';

    const chosenParts = () => album.STYLES.find((s) => s.key === select.value).parts;
    const refresh = () => {
        const parts = album.resolve({ saved: registry.readAlbum() }).parts;
        tick.checked = parts !== null;
        styleLabel.hidden = preview.hidden = parts === null;
        if (parts === null) { return; }
        const match = album.STYLES.find((s) => JSON.stringify(s.parts) === JSON.stringify(parts));
        if (match) { select.value = match.key; }
        const song = typeof currentSong === 'function' ? currentSong() : null;
        const text = album.render(parts, song || EXAMPLE_SONG);
        preview.textContent = (song ? 'This song: ' : 'Example: ') + (text || 'blank (nothing to write)');
    };
    tick.addEventListener('change', () => {
        registry.saveAlbum(tick.checked ? { mode: 'own', parts: chosenParts() } : { mode: 'off' });
        refresh();
    });
    select.addEventListener('change', () => {
        registry.saveAlbum({ mode: 'own', parts: chosenParts() });
        refresh();
    });
    /* Another menu may have changed the choice, and the editor's song may have changed. */
    tick.addEventListener('focus', refresh);
    select.addEventListener('focus', refresh);
    if (typeof parent.closest === 'function') {
        parent.closest('.dropdown, .btn-group')?.addEventListener('show.bs.dropdown', refresh);
    }

    panel.append(tickLabel, styleLabel, preview);
    refresh();
}

/* Where one list offers several formats, the choices show only for ProPresenter 7. */
function followFormat(panel, showFor) {
    if (showFor) { panel.hidden = showFor.select.value !== showFor.value; }
}
