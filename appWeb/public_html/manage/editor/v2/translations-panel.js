/* ==========================================================================
 *  translations-panel.js — "Same hymn in other languages" in the v2 editor's
 *                          Links tab (#1601, decision D-144)
 *
 *  ELI5: a hymn can exist as several separate songs, one per language
 *  ("Amazing Grace" and the Spanish song "Sublime gracia"). A translation
 *  link says "this song's Spanish version is that song". Until now only the
 *  old editor could add, change or remove them; this panel is the new
 *  editor's version.
 *
 *  HOW IT WORKS.
 *   - The list shows the links that go FROM this song OUTWARD. A link made
 *     here does not appear on the other song's own list.
 *   - Nothing is sent while you pick or type (rule #58, D-024). Every change
 *     is held, marked "waiting for Save", and the whole wanted list is sent
 *     in one go when you press Save.
 *   - The save sends the whole wanted list AND the list as it was loaded
 *     (`base`). The server saves only when the stored links still equal
 *     `base`; otherwise it answers 409 reason "changed" with the current
 *     list, this panel shows that list, keeps what you wanted, and asks you
 *     to check it and press Save again (rule #35: status + reason, never
 *     the sentence).
 *   - Pick-only: you can only link to a song that already exists (rule #43
 *     applies to registries; a song is made in its own editor, not here).
 *   - Language starts as the picked song's own language and is editable
 *     (the shared language picker). It must be set: a link with no real
 *     language is refused here, in plain words, before anything is held.
 *     One song can have one link per language, so a second link in the
 *     same language replaces the first (and says so).
 *
 *  mountTranslationsPanel(container, { api, songId, toast }) -> teardown fn
 *
 *  @link appWeb/public_html/manage/editor/api2.php              song_translations / song_search / song_translations_save
 *  @link appWeb/public_html/includes/song_translations_panel.php the server half
 *  @link appWeb/public_html/manage/editor/v2/alt-titles-panel.js  the sibling panel this one mirrors
 * ========================================================================== */

import { getPendingQueue, queueWrite, cancelWrite, waitingOps } from './pending-host.js';
import { buildIetfPicker } from './enrichment-panel.js';

const QUEUE_KEY = 'translations';
let panelSeq = 0;

/** The bits of a link the save sends. */
function toWire(list) {
    return list.map((t) => ({ songId: t.songId, language: t.language }));
}

/** The comparison key for one link: the song and the language, case-insensitive (the server tidies the language the same way). */
function linkKey(t) {
    return String(t.songId).trim().toLowerCase() + '|' + String(t.language || '').trim().toLowerCase();
}

function sameLinks(a, b) {
    const ka = a.map(linkKey).sort();
    const kb = b.map(linkKey).sort();
    return ka.length === kb.length && ka.every((k, i) => k === kb[i]);
}

function songLabel(t) {
    const bits = [];
    if (t.songbook) { bits.push(t.songbook + (t.number ? ' ' + t.number : '')); }
    const where = bits.length ? ' (' + bits.join('') + ')' : '';
    return (t.title || t.songId) + where;
}

/**
 * @param {HTMLElement} container
 * @param {{api: object, songId: string, toast?: Function}} opts
 * @returns {Function} teardown
 */
export function mountTranslationsPanel(container, opts) {
    const api    = opts && opts.api;
    const songId = opts && opts.songId ? String(opts.songId) : '';
    const toast  = (opts && opts.toast) || function () {};
    let disposed = false;
    const q = getPendingQueue('translations', songId);
    const uid = 'ed2-trans-' + (++panelSeq);

    let base = [];      // the links as the server held them when last loaded
    let wanted = [];    // the links the person wants (starts equal to base)
    let picked = null;  // the song chosen in the search box, not yet added
    let picker = null;  // the language picker for the next link

    const wrap = document.createElement('div');
    wrap.className = 'col-12';
    const fieldset = document.createElement('fieldset');
    fieldset.className = 'border rounded p-3';
    const legend = document.createElement('legend');
    legend.className = 'float-none w-auto px-2 h6 mb-0';
    legend.textContent = 'Same hymn in other languages';
    fieldset.appendChild(legend);

    const intro = document.createElement('p');
    intro.className = 'form-text small mt-0';
    intro.textContent = 'Link this song to the same hymn in another language. The list shows links from this song to the others; a link made here does not appear on the other song’s own list. Changes are held until you press Save.';
    fieldset.appendChild(intro);

    const list = document.createElement('ul');
    list.setAttribute('role', 'list');
    list.className = 'list-unstyled mb-2 small';

    const status = document.createElement('div');
    status.className = 'form-text small';
    status.setAttribute('role', 'status');
    status.textContent = 'Loading…';

    const notice = document.createElement('div');
    notice.className = 'alert alert-warning small py-2 d-none';
    notice.setAttribute('role', 'alert');

    /* ---- add row ---- */
    const addRow = document.createElement('div');
    addRow.className = 'row g-2 align-items-start mt-1';

    const songCol = document.createElement('div');
    songCol.className = 'col-12 col-md-5 position-relative';
    const songLab = document.createElement('label');
    songLab.className = 'visually-hidden';
    songLab.htmlFor = uid + '-song';
    songLab.textContent = 'Song in the other language';
    const songInput = document.createElement('input');
    songInput.type = 'text';
    songInput.id = uid + '-song';
    songInput.className = 'form-control form-control-sm';
    songInput.placeholder = 'Find the song in the other language…';
    songInput.autocomplete = 'off';
    const songHidden = document.createElement('input');
    songHidden.type = 'hidden';
    songCol.append(songLab, songInput, songHidden);

    const langCol = document.createElement('div');
    langCol.className = 'col-12 col-md-5';
    const langHost = document.createElement('div');
    langCol.appendChild(langHost);

    const btnCol = document.createElement('div');
    btnCol.className = 'col-12 col-md-2';
    const addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.className = 'btn btn-sm btn-outline-primary w-100';
    addBtn.textContent = 'Add link';
    btnCol.appendChild(addBtn);

    addRow.append(songCol, langCol, btnCol);
    fieldset.append(notice, list, status, addRow);
    wrap.appendChild(fieldset);
    container.appendChild(wrap);

    function setPicker(tag) {
        langHost.innerHTML = '';
        picker = buildIetfPicker(tag || '');
        langHost.appendChild(picker.el);
    }
    setPicker('');

    function showNotice(text) {
        notice.textContent = text || '';
        notice.classList.toggle('d-none', !text);
    }

    function setAddEnabled(on) {
        addBtn.disabled = !on;
        songInput.disabled = !on;
    }

    /* ---- drawing ---- */
    const waitingKeys = () => new Set(base.map(linkKey));

    function renderRows() {
        list.innerHTML = '';
        if (!wanted.length) {
            const li = document.createElement('li');
            li.className = 'text-muted fst-italic';
            li.textContent = 'No translation links yet.';
            list.appendChild(li);
            return;
        }
        const stored = waitingKeys();
        const isWaiting = waitingOps(q).length > 0;
        wanted.forEach((t) => {
            const li = document.createElement('li');
            li.setAttribute('role', 'listitem');
            li.className = 'd-flex align-items-center gap-2 mb-1';
            const name = document.createElement('span');
            name.className = 'text-truncate';
            name.textContent = songLabel(t);
            const meta = document.createElement('span');
            meta.className = 'text-body-secondary text-truncate';
            const bits = [t.language];
            if (isWaiting && !stored.has(linkKey(t))) { bits.push('waiting for Save'); }
            meta.textContent = '(' + bits.join(' — ') + ')';
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'btn btn-sm btn-outline-danger py-0 px-1 ms-auto';
            rm.textContent = '✕';
            rm.setAttribute('aria-label', 'Remove the ' + t.language + ' link to ' + songLabel(t));
            rm.addEventListener('click', () => { wanted = wanted.filter((x) => x !== t); changed(); });
            li.append(name, meta, rm);
            list.appendChild(li);
        });
    }

    /* ---- holding the change until Save ---- */
    async function send() {
        let res;
        try {
            res = await api.saveTranslations(songId, toWire(wanted), toWire(base));
        } catch (e) {
            if (e && e.status === 409 && e.reason === 'changed') {
                /* Someone else changed the links. Show what is there now, keep what the person wanted, ask them to look. */
                try {
                    const cur = await api.listTranslations(songId);
                    if (!disposed && cur && Array.isArray(cur.translations)) { base = cur.translations; }
                } catch (_e) { /* the old base stays; the next save will say changed again */ }
                showNotice('The translation links were changed by someone else after you opened this song, so nothing was saved. Your changes are still here. Check the list, then press Save again.');
                renderRows();
                return false;
            }
            if (e && e.status === 409 && e.reason === 'not_migrated') {
                toast('Translation links are not available on this server yet.', 'warning');
                return false;
            }
            toast('Could not save translation links: ' + (e && e.message ? e.message : 'unknown error'), e && e.status === 422 ? 'warning' : 'danger');
            return false;
        }
        const back = Array.isArray(res.translations) ? res.translations : [];
        /* Read-back: every link that was wanted must now be stored, or it is not "saved" (the save core can skip a
           link it cannot write and says so in `warnings`). */
        const missing = wanted.filter((w) => !back.some((b) => linkKey(b) === linkKey(w)));
        base = back;
        showNotice('');
        if (Array.isArray(res.warnings) && res.warnings.length) {
            toast(res.warnings.join(' '), 'warning');
        }
        if (missing.length) {
            wanted = wanted.filter((w) => !missing.includes(w));
            renderRows();
            toast('Some translation links could not be saved: ' + missing.map(songLabel).join(', ') + '.', 'warning');
            return false;
        }
        wanted = back.map((t) => Object.assign({}, t));
        renderRows();
        return true;
    }

    function changed() {
        if (sameLinks(wanted, base)) {
            cancelWrite(q, QUEUE_KEY);
        } else {
            queueWrite(q, QUEUE_KEY, { op: 'save', count: wanted.length }, () => send());
        }
        renderRows();
    }

    /* ---- adding ---- */
    function onAdd() {
        if (!picked) {
            toast('Pick a song from the list first. If it is not there, add that song first, then link it here.', 'warning');
            return;
        }
        if (picked.id.toLowerCase() === songId.toLowerCase()) {
            toast('A song cannot be linked to itself.', 'warning');
            return;
        }
        const tag = picker ? picker.getTag() : '';
        if (!tag || tag.toLowerCase() === 'und') {
            toast('Set the language of ' + (picked.title || picked.id) + ' first.', 'warning');
            return;
        }
        const next = { songId: picked.id, language: tag, title: picked.title, songbook: picked.songbook, number: picked.number, translator: '', verified: false };
        if (wanted.some((t) => linkKey(t) === linkKey(next))) {
            toast('That link is already in the list.', 'info');
            return;
        }
        const sameLanguage = wanted.find((t) => String(t.language).toLowerCase() === tag.toLowerCase());
        if (sameLanguage) {
            wanted = wanted.filter((t) => t !== sameLanguage);
            toast('A song has one link per language, so this replaces the earlier ' + tag + ' link to ' + songLabel(sameLanguage) + '.', 'info');
        }
        wanted.push(next);
        picked = null;
        songInput.value = '';
        songHidden.value = '';
        setPicker('');
        changed();
    }
    addBtn.addEventListener('click', onAdd);

    /* ---- the song search (pick-only) ---- */
    let detach = null;
    if (window.iHymnsPlaceSearch && typeof window.iHymnsPlaceSearch.attach === 'function') {
        detach = window.iHymnsPlaceSearch.attach(songInput, {
            hiddenIdInput: songHidden,
            minChars: 2,
            pickMode: 'value',
            noun: { singular: 'song', plural: 'songs' },
            searchUrl: (term) => '/manage/editor/api2?action=song_search&q=' + encodeURIComponent(term) + '&limit=20&exclude=' + encodeURIComponent(songId),
            parseResults: (d) => (d.songs || []).map((s) => ({
                id: s.id,
                display_name: s.title,
                hint: (s.songbook ? s.songbook + (s.number ? ' ' + s.number : '') : '') + (s.language ? ' · ' + s.language : ''),
                _song: s,
            })),
            onSelect: (c) => {
                const s = c._song || { id: c.id, title: c.display_name, songbook: '', number: null, language: '' };
                picked = { id: s.id, title: s.title, songbook: s.songbook, number: s.number, language: s.language };
                /* The language starts as the picked song's own language, and can be changed. */
                setPicker(s.language && String(s.language).toLowerCase() !== 'und' ? s.language : '');
            },
        }) || null;
    }
    /* Typing again after a pick means the pick no longer stands. */
    songInput.addEventListener('input', () => { if (picked && songInput.value !== picked.title) { picked = null; songHidden.value = ''; } });

    /* ---- initial load ---- */
    q.view = { render: renderRows, reload: () => Promise.resolve() };
    setAddEnabled(false);
    api.listTranslations(songId).then((res) => {
        if (disposed) { return; }
        if (res && res.tableMissing) {
            status.textContent = 'Translation-link storage is not set up on this install.';
            list.innerHTML = '';
            addRow.style.display = 'none';
            return;
        }
        base = (res && Array.isArray(res.translations)) ? res.translations : [];
        wanted = base.map((t) => Object.assign({}, t));
        status.textContent = '';
        renderRows();
        setAddEnabled(true);
    }).catch((e) => {
        if (disposed) { return; }
        status.textContent = 'Could not load translation links (' + ((e && e.status) || '?') + ').';
    });

    return function teardown() {
        disposed = true;
        if (q.view && q.view.render === renderRows) { q.view = null; }
        addBtn.removeEventListener('click', onAdd);
        if (typeof detach === 'function') { try { detach(); } catch (_e) { /* ignore */ } }
        if (wrap.parentNode) { wrap.parentNode.removeChild(wrap); }
    };
}
