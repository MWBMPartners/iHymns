/* ==========================================================================
 *  links-tab.js — the v2 Song Editor "Links" tab (#1200, Phase 3)
 *
 *  External links (Hymnary, YouTube, Spotify, Wikipedia, …). This tab is a thin
 *  wrapper over the SHARED card-list editor the whole codebase uses
 *  (window.iHymnsExtLinksEditor, #833) + its URL→provider auto-detect
 *  (window.iHymnsLinkDetect, #845) — per CLAUDE.md #15 we reuse those modules,
 *  never fork a per-entity links editor or re-inline a provider regex list.
 *
 *  Persistence is a debounced RECONCILE (DELETE-then-INSERT) through
 *  api2.php link_save_all → the same saveExternalLinksForRow() helper the
 *  songbook/work surfaces use. Links are a bounded sub-form with no dual-save
 *  path, so a reconcile is safe here (no #1178-style race) and lets us keep the
 *  shared module's DOM + field naming verbatim. A failed save surfaces a real
 *  error; the typed rows stay in the DOM for retry.
 *
 *  mountLinksTab(container, { store, api, songId, toast, registerFlush }) -> teardown fn
 *  Hydrates from the store's `links` slice: [{ typeId, url, note, verified, sortOrder }, ...].
 *  Link TYPES come from window._iHymnsLinkTypes (emitted by editor2.php, like index.php).
 *
 *  registerFlush(fn) — #1846: hands the shell a "flush my pending debounced
 *  save now" function for its manual Save button. See flushPending() below.
 * ========================================================================== */

import { createPendingWrites } from './pending-writes.js';

export function mountLinksTab(container, opts) {
    const { store, api, songId } = opts;
    const toast = opts.toast || function () {};
    /* #1846 — hand the shell a "flush me now" function once, at mount time
       (a plain injected callback, not a DOM event — rule #35/#1581). Defaults
       to a no-op so the tab still mounts standalone in a test harness that
       doesn't pass registerFlush. */
    const registerFlush = opts.registerFlush || function () {};

    container.innerHTML = '';

    const intro = document.createElement('p');
    intro.className = 'text-muted small';
    intro.textContent = 'Paste a URL — the provider auto-detects. Changes are saved when you press Save.';

    const rowsEl = document.createElement('div');
    rowsEl.id = 'v2-link-rows';
    rowsEl.className = 'd-flex flex-column gap-2 mb-2';

    const addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.className = 'btn btn-sm btn-outline-primary';
    addBtn.innerHTML = '<i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add link';

    container.append(intro, rowsEl, addBtn);

    /* The shared module is a global IIFE (loaded as a classic <script> before
       this module). If it didn't load, fail visibly rather than silently. */
    if (!window.iHymnsExtLinksEditor || typeof window.iHymnsExtLinksEditor.mount !== 'function') {
        rowsEl.innerHTML = '<div class="alert alert-warning py-2 small mb-0">The external-links editor module did not load.</div>';
        return function () { container.innerHTML = ''; };
    }

    const editor = window.iHymnsExtLinksEditor.mount({ rowsEl: rowsEl, addBtnEl: addBtn, undoRemove: true });   // #2289: removing a link offers Undo for 10 s
    editor.setRows((store.get('links') || []).map((l) => ({
        typeId: l.typeId, url: l.url, note: l.note, verified: !!l.verified,
    })));

    /* Read the live DOM (not the stale slice) so an in-flight edit is never
       clobbered — querySelectorAll returns rows in document (display) order. */
    function captureRows() {
        const sels  = rowsEl.querySelectorAll('select[name="ext_link_type_ids[]"]');
        const urls  = rowsEl.querySelectorAll('input[name="ext_link_urls[]"]');
        const notes = rowsEl.querySelectorAll('input[name="ext_link_notes[]"]');
        const vers  = rowsEl.querySelectorAll('input[name="ext_link_verified[]"]');
        const rows = [];
        for (let i = 0; i < sels.length; i++) {
            rows.push({
                typeId:   parseInt(sels[i].value, 10) || 0,
                url:      ((urls[i] && urls[i].value) || '').trim(),
                note:     ((notes[i] && notes[i].value) || '').trim(),
                verified: (vers[i] && vers[i].checked) ? 1 : 0,
            });
        }
        return rows;
    }

    /* #2287 — the whole reconciled row list is one queued change (key 'all'),
       sent on Save (or after the auto-save delay when an admin switched it on).
       It replaces the old debounce timer + `pendingSave` flag. Links cannot yet
       be put back from a private draft (the payload is the live DOM rows), so
       this queue is left out of drafts for now. */
    const pw = createPendingWrites(Object.assign({ tab: 'links', phase: 'content' }, opts.pendingOptions || {}));
    const registerPending = opts.registerPending || function () {};
    /* #1851 — resolves TRUE on success, FALSE on failure (never rejects);
       flushPending() below turns FALSE into the 1-failure count the shell's
       Save button expects (see its @returns doc). */
    async function save() {
        try {
            const res = await api.saveLinks(songId, captureRows());
            /* Adopt the canonical persisted rows (no subscriber re-renders this
               tab — the DOM is authoritative while mounted — so this is safe
               bookkeeping that keeps the slice fresh for re-mount/preview). */
            store.set('links', res.links || []);
            return true;
        } catch (e) {
            toast('Could not save links: ' + e.message, 'danger');
            return false;
        }
    }
    /** Queue "save the whole link list as it is now". Sent on Save (or after the auto-save delay). */
    function debouncedSave() {
        pw.queue('all', 'links', () => save());
    }

    /**
     * #1846 — the shell's Save button's hook into this tab: reconcile the whole row list now.
     * Resolves to the COUNT of saves that FAILED (0 or 1); never rejects. A failed save stays queued (#2287).
     */
    function flushPending() { return pw.flush(); }
    registerFlush(flushPending);
    registerPending(pw);

    /* input/change bubble up from every field (incl. the auto-detect's
       programmatic select change). A remove click bubbles AFTER the shared
       module's own handler has removed the card, so the capture sees the
       remaining rows. */
    function onEdit() { debouncedSave(); }
    function onClick(e) {
        if (e.target.closest('[data-action=remove-ext-link]')) { debouncedSave(); }
    }
    rowsEl.addEventListener('input', onEdit);
    rowsEl.addEventListener('change', onEdit);
    rowsEl.addEventListener('click', onClick);

    return function teardown() {
        pw.discard();   // #1846 — no lingering pending-flush state once the tab is gone
        rowsEl.removeEventListener('input', onEdit);
        rowsEl.removeEventListener('change', onEdit);
        rowsEl.removeEventListener('click', onClick);
        container.innerHTML = '';
    };
}
