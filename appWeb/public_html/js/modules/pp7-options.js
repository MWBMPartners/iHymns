/**
 * iHymns — the ProPresenter options panel (#2296 step 7)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the choices shown beside every ProPresenter button: "what comes before
 * the words", "look", and a tick box for the Album. Choose once; this device
 * remembers.
 *
 * Detail: the one panel for the public song and songbook menus, the set list
 * and both editors. The lists and the saved value live in
 * manage/editor/pp7-looks.js; the exporter reads the saved value itself, so no
 * screen has to pass it on. Lines per slide keeps its own control on each
 * screen, because every format uses it.
 */
/* Side effect only: sets window.iHymnsPP7Looks. */
import '../../manage/editor/pp7-looks.js';

/**
 * Add the panel to `parent`, once.
 * @param {Element|null} parent
 * @param {{before?: Element|null}} [where]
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

    const tickLabel = doc.createElement('label');
    tickLabel.className = 'd-flex gap-2 align-items-start small mb-1';
    const tick = doc.createElement('input');
    tick.type = 'checkbox';
    tick.className = 'form-check-input pp7-option';
    tick.dataset.pp7Option = 'albumSongbook';
    tick.checked = saved.albumSongbook;
    tick.addEventListener('change', () => registry.save({ albumSongbook: tick.checked }));
    tick.addEventListener('focus', () => { tick.checked = registry.read().albumSongbook; });
    const tickText = doc.createElement('span');
    tickText.textContent = 'ProPresenter: put songbook and number in Album';
    tickLabel.append(tick, tickText);
    panel.appendChild(tickLabel);

    parent.insertBefore(panel, where.before || null);
    if (where.showFor) {
        where.showFor.select.addEventListener('change', () => followFormat(panel, where.showFor));
        followFormat(panel, where.showFor);
    }
    return panel;
}

/* Where one list offers several formats, the choices show only for ProPresenter 7. */
function followFormat(panel, showFor) {
    if (showFor) { panel.hidden = showFor.select.value !== showFor.value; }
}
