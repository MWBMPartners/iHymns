/**
 * iHymns — the ProPresenter options panel (#2296 step 7)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the choices shown beside every ProPresenter button: "what comes before
 * the words", "look", and for the Album box a tick, what it will say and a
 * "Change" button. Choose once; this device remembers.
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
import { apiFetch } from '../utils/api-client.js';
import { STORAGE_AUTH_TOKEN } from '../constants.js';

/* The signed-in person's churches that set an Album default (#2486). Signed
   out answers none; any other failure is "could not be read". */
async function readChurches() {
    let signedIn = false;
    try { signedIn = !!localStorage.getItem(STORAGE_AUTH_TOKEN); } catch (_e) { /* storage blocked */ }
    /* The admin pages sign in by cookie. A signed-out visitor elsewhere is not asked about. */
    if (!signedIn && !String(window.location?.pathname || '').startsWith('/manage/')) { return []; }
    const res = await apiFetch('/api?action=my_organisations', {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', auth: true,
    });
    if (res.status === 401) { return []; }
    if (!res.ok) { throw new Error('HTTP ' + res.status); }
    const data = await res.json();
    return (data.organisations || [])
        .filter((org) => org.exportDefaults?.pp7Album)
        .map((org) => ({ id: org.id, name: org.name, ...org.exportDefaults.pp7Album }));
}
if (typeof window !== 'undefined') { window.iHymnsPP7Looks?.setChurchLoader(readChurches); }

/* Shown where there is no one song to preview (a songbook or set list). */
const EXAMPLE_SONG = { songbookName: 'Mission Praise', songbook: 'MP', number: 1008, title: 'Amazing grace' };

/**
 * Add the panel to `parent`, once.
 * @param {Element|null} parent
 * @param {{before?: Element|null, showFor?: object, song?: () => object|null,
 *          fullSong?: () => Promise<object>}} [where]
 *   song: the one song on this screen, for the Album preview; fullSong: the
 *   same song with every detail, when the screen only shows some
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

    addAlbum(doc, panel, parent, where);

    parent.insertBefore(panel, where.before || null);
    if (where.showFor) {
        where.showFor.select.addEventListener('change', () => followFormat(panel, where.showFor));
        followFormat(panel, where.showFor);
    }
    return panel;
}

/* Parts that only need what a screen already shows about its song. */
const ON_SCREEN = new Set(['text', 'songbook.name', 'songbook.abbr', 'song.number']);

const WHERE_FROM = { once: 'Just this time', usual: 'Your usual choice' };

/* The Album box (#2486): a tick, what it will say, where that choice came from
   and "Change", which opens the builder. In Settings there is no one download,
   so no "just this time". Without the two registries' Album half the box stays
   blank and nothing shows. */
function addAlbum(doc, panel, parent, { song: currentSong, fullSong, settings = false }) {
    const registry = window.iHymnsPP7Looks;
    const album = window.iHymnsPP7Album;
    if (!album || !registry.readAlbum) { return; }

    const make = (tag, className, text) => {
        const el = doc.createElement(tag);
        el.className = className;
        if (text !== undefined) { el.textContent = text; }
        return el;
    };
    const tickLabel = make('label', 'd-flex gap-2 align-items-start small mb-1');
    const tick = make('input', 'form-check-input pp7-option');
    tick.type = 'checkbox';
    tick.dataset.pp7Option = 'album';
    tickLabel.append(tick, make('span', '', 'ProPresenter: fill in the Album box'));
    const preview = make('div', 'pp7-album-preview small text-body-secondary text-break');
    const source = make('div', 'pp7-album-source small text-body-secondary fst-italic');
    const change = make('button', 'btn btn-outline-secondary btn-sm pp7-album-change mt-1 mb-1', 'Change');
    change.type = 'button';
    change.dataset.pp7Option = 'albumChange';
    change.setAttribute('aria-label', 'Change what the Album box says');
    /* Shown only when the person's churches use different styles. */
    const ask = make('fieldset', 'pp7-album-ask small mb-1');
    ask.hidden = true;
    let asked = '';
    const askWhich = (churches) => {
        const key = JSON.stringify(churches.map((c) => [c.id, c.name]));
        if (key === asked) { return; }
        asked = key;
        ask.textContent = '';
        ask.append(make('legend', 'small mb-1 fs-6',
            'Your churches use different styles. Which should iHymns follow?'));
        churches.forEach((church) => {
            const button = make('button', 'btn btn-outline-secondary btn-sm me-1 mb-1', church.name);
            button.type = 'button';
            button.addEventListener('click', () => {
                registry.saveAlbum({ mode: 'org', org: church.id });
                refresh();
                tick.focus?.();
            });
            ask.append(button);
        });
    };

    const chosen = () => album.resolve({
        once: settings ? null : registry.peekAlbumOnce(), saved: registry.readAlbum(),
        churches: registry.albumChurches(),
    });
    const onScreen = () => (typeof currentSong === 'function' ? currentSong() : null);

    /* The song with every detail, fetched only when a chosen tag needs it and
       kept for this song. */
    let full = null;
    let fullFor = '';
    const fetchFull = async () => {
        const key = JSON.stringify(onScreen());
        if (fullFor !== key) { full = await fullSong(); fullFor = key; }
        return full;
    };

    let lastParts = null;
    const show = (parts, song) => {
        const text = album.render(parts, song || EXAMPLE_SONG);
        preview.textContent = (song ? 'This song: ' : 'Example: ') + (text || 'blank (nothing to write)');
    };
    const refresh = () => {
        const answer = chosen();
        const parts = answer.parts;
        tick.checked = parts !== null;
        preview.hidden = parts === null;
        source.textContent = answer.from === 'church' && answer.church
            ? 'Set by ' + answer.church.name : WHERE_FROM[answer.from] || '';
        source.hidden = source.textContent === '';
        ask.hidden = !answer.ask;
        if (answer.ask) { askWhich(registry.albumChurches()); }
        if (parts === null) { return; }
        lastParts = parts;
        const song = onScreen();
        show(parts, song);
        if (song && typeof fullSong === 'function' && parts.some((p) => !ON_SCREEN.has(p.k))) {
            fetchFull().then((all) => {
                if (all && JSON.stringify(chosen().parts) === JSON.stringify(parts)) { show(parts, all); }
            }).catch(() => { /* offline: the page's own details stay */ });
        }
    };

    tick.addEventListener('change', () => {
        registry.saveAlbum(tick.checked
            ? { mode: 'own', parts: lastParts || album.STYLES[0].parts } : { mode: 'off' });
        refresh();
    });
    const loadThenRefresh = () => { registry.loadChurches().then(refresh); };
    change.addEventListener('click', async () => {
        /* The builder opens over the page, not inside the menu; focus comes back to the menu's button. */
        const toggle = parent.closest?.('.dropdown, .btn-group')?.querySelector('[data-bs-toggle="dropdown"]') || null;
        if (toggle) { window.bootstrap?.Dropdown?.getOrCreateInstance(toggle).hide(); }
        const actions = [{
            id: 'usual', label: 'Save as my usual', primary: true,
            run: (parts) => { registry.saveAlbum({ mode: 'own', parts }); refresh(); },
        }];
        if (!settings) {
            actions.unshift({
                id: 'once', label: 'Use just this time',
                run: (parts) => { registry.setAlbumOnce({ mode: 'own', parts }); refresh(); },
            });
        }
        await registry.loadChurches();
        registry.albumChurches().filter((c) => c.on).forEach((church) => {
            actions.unshift({
                id: 'follow-' + church.id, label: 'Follow ' + church.name, needsParts: false,
                run: () => { registry.saveAlbum({ mode: 'org', org: church.id }); refresh(); },
            });
        });
        try {
            const { openAlbumDialog } = await import('./pp7-album-dialog.js');
            await openAlbumDialog({
                trigger: toggle || change,
                song: onScreen(),
                fullSong: onScreen() && typeof fullSong === 'function' ? fetchFull : undefined,
                parts: chosen().parts || undefined,
                actions,
            });
        } catch (e) {
            source.textContent = 'The Album box choices could not be opened. Check your connection and try again.';
            source.hidden = false;
        }
    });
    /* Another menu may have changed the choice, and the editor's song may have changed. */
    tick.addEventListener('focus', refresh);
    change.addEventListener('focus', refresh);
    if (typeof parent.closest === 'function') {
        parent.closest('.dropdown, .btn-group')?.addEventListener('show.bs.dropdown', loadThenRefresh);
    }
    registry.onAlbumChange(() => {
        if (panel.isConnected === false) { return false; }
        refresh();
        return true;
    });

    panel.append(tickLabel, preview, source, ask, change);
    refresh();
    loadThenRefresh();
}

/**
 * The same choice on the Settings page, without "just this time".
 * @param {Element|null} box
 */
export function mountPp7AlbumSetting(box) {
    if (!box || !window.iHymnsPP7Looks || box.querySelector('.pp7-options')) { return null; }
    const doc = box.ownerDocument || document;
    const panel = doc.createElement('div');
    panel.className = 'pp7-options';
    box.appendChild(panel);
    addAlbum(doc, panel, box, { settings: true });
    return panel;
}

/* Where one list offers several formats, the choices show only for ProPresenter 7. */
function followFormat(panel, showFor) {
    if (showFor) { panel.hidden = showFor.select.value !== showFor.value; }
}
