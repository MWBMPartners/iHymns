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
 *     list. This panel then MERGES: only the changes YOU made (against the
 *     old list) are applied on top of the new one, so a link somebody else
 *     added or changed is kept. It says what they changed, flags any language
 *     you both changed (yours is shown, with a "Use theirs" button), and asks
 *     you to press Save again (rule #35: status + reason, never the
 *     sentence). While such a language is unsettled, auto-save does not send
 *     the list: only pressing Save, or choosing, does.
 *   - Changes you make while a Save is still on its way are kept: the reply
 *     is merged the same way, against the list that was sent.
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

/** One link per language per song, so the language is the slot a link sits in. */
function byLanguage(list) {
    return new Map(list.map((t) => [String(t.language || '').trim().toLowerCase(), t]));
}

/**
 * Three-way merge. `from` is the list both sides started from, `mine` is what
 * this person has now, `theirs` is what the server holds now. Per language:
 * if this person did not touch it, the server's wins; if they did, theirs is
 * kept only when the server did not move too (otherwise it is a conflict: this
 * person's choice is shown, and reported so they can see it).
 */
function mergeLinks(from, mine, theirs) {
    const f = byLanguage(from), m = byLanguage(mine), t = byLanguage(theirs);
    const val = (x) => (x ? linkKey(x) : '');
    const merged = [];
    const changes = [];     // what the server changed: {before, after}
    const conflicts = [];   // both changed the same language: {mine, theirs}
    for (const lang of new Set([...t.keys(), ...m.keys(), ...f.keys()])) {
        const before = f.get(lang), me = m.get(lang), them = t.get(lang);
        const iChanged = val(me) !== val(before);
        const theyChanged = val(them) !== val(before);
        if (theyChanged) { changes.push({ before, after: them }); }
        if (iChanged && theyChanged && val(me) !== val(them)) { conflicts.push({ lang, mine: me, theirs: them }); }
        const keep = iChanged ? me : them;
        if (keep) { merged.push(Object.assign({}, keep)); }
    }
    return { merged, changes, conflicts };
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
    const unsettled = new Map();   // language -> this person's side of a conflict they have not decided yet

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

    function showNotice(text, lines, conflicts) {
        notice.textContent = text || '';
        (lines || []).forEach((line) => {
            const div = document.createElement('div');
            div.textContent = line;
            notice.appendChild(div);
        });
        (conflicts || []).forEach((c) => {
            const div = document.createElement('div');
            div.className = 'mt-1';
            const lang = (c.mine || c.theirs).language;
            const words = document.createElement('span');
            words.textContent = 'You both changed the ' + lang + ' link. Yours: '
                + (c.mine ? songLabel(c.mine) : 'removed') + '. Theirs: '
                + (c.theirs ? songLabel(c.theirs) : 'removed') + '. Yours is in the list. ';
            const use = document.createElement('button');
            use.type = 'button';
            use.className = 'btn btn-sm btn-outline-secondary py-0 px-1';
            use.textContent = 'Use theirs';
            use.setAttribute('aria-label', 'Use their ' + lang + ' link instead of yours');
            use.addEventListener('click', () => {
                wanted = wanted.filter((t) => String(t.language).trim().toLowerCase() !== c.lang);
                if (c.theirs) { wanted.push(Object.assign({}, c.theirs)); }
                div.textContent = 'Their ' + lang + ' link is now in the list.';
                changed();
            });
            div.append(words, use);
            notice.appendChild(div);
        });
        notice.classList.toggle('d-none', !text);
    }

    /** One plain line for each thing somebody else changed. */
    function describeChange(c) {
        if (!c.before) { return 'They added a ' + c.after.language + ' link to ' + songLabel(c.after) + '.'; }
        if (!c.after) { return 'They removed the ' + c.before.language + ' link to ' + songLabel(c.before) + '.'; }
        return 'They changed the ' + c.after.language + ' link from ' + songLabel(c.before) + ' to ' + songLabel(c.after) + '.';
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
        /* What goes out now. The person can go on changing `wanted` while this is on its way. */
        const sent = wanted.slice();
        const sentBase = base;
        let res;
        try {
            res = await api.saveTranslations(songId, toWire(sent), toWire(sentBase));
        } catch (e) {
            if (e && e.status === 409 && e.reason === 'changed') {
                /* Someone else changed the links. Put this person's own changes on top of the new list. */
                let current = null;
                try {
                    const cur = await api.listTranslations(songId);
                    if (cur && Array.isArray(cur.translations)) { current = cur.translations; }
                } catch (_e) { /* the old base stays; the next save will say changed again */ }
                if (disposed) { return false; }
                if (!current) {
                    showNotice('The translation links were changed by someone else after you opened this song, so nothing was saved. The new list could not be loaded. Your changes are still here; press Save to try again.');
                    return false;
                }
                const m = mergeLinks(sentBase, wanted, current);
                base = current;
                wanted = m.merged;
                /* They had already made every change this person wanted: nothing is lost or left to save. */
                if (!m.conflicts.length && sameLinks(wanted, current)) {
                    unsettled.clear();
                    if (sameLinks(current, sent)) { showNotice(''); }
                    else { showNotice('Someone else changed the translation links too. Your changes are already saved; the list now shows theirs as well.', m.changes.map(describeChange)); }
                    changed();
                    return true;
                }
                m.conflicts.forEach((c) => unsettled.set(c.lang, c.mine ? linkKey(c.mine) : ''));
                showNotice('The translation links were changed by someone else after you opened this song, so nothing was saved. Their changes are now in the list, and yours are still here. Check it, then press Save again.',
                    m.changes.map(describeChange), m.conflicts);
                /* Auto-save must not settle a disagreement for them (changed() holds the list). */
                changed();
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
        /* Read-back: every link that was sent must now be stored, or it is not "saved" (the save core can skip a
           link it cannot write and says so in `warnings`). */
        const missing = sent.filter((w) => !back.some((b) => linkKey(b) === linkKey(w)));
        /* Changes made since sending are re-applied on top of what is now stored. */
        wanted = mergeLinks(sent, wanted, back).merged;
        base = back;
        unsettled.clear();
        showNotice('');
        if (Array.isArray(res.warnings) && res.warnings.length) {
            toast(res.warnings.join(' '), 'warning');
        }
        changed();   // queues what is still different, or clears the queue
        if (missing.length) {
            toast('Some translation links could not be saved: ' + missing.map(songLabel).join(', ') + '.', 'warning');
            return false;
        }
        return true;
    }

    function changed() {
        /* A conflict is settled once the person changes what the list holds for that language. */
        const now = byLanguage(wanted);
        for (const [lang, mine] of unsettled) {
            if ((now.has(lang) ? linkKey(now.get(lang)) : '') !== mine) { unsettled.delete(lang); }
        }
        if (sameLinks(wanted, base)) {
            unsettled.clear();
            cancelWrite(q, QUEUE_KEY);
        } else {
            queueWrite(q, QUEUE_KEY, { op: 'save', count: wanted.length }, () => send(), { hold: unsettled.size > 0 });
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
