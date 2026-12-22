/**
 * iHymns — edit-form-guard.js: unsaved-changes warning + local draft for an edit drawer or modal (#2288, plan P5b)
 *
 * ELI5: the musician drawer and the tune, publisher and work edit pop-ups are ONE form that
 * JavaScript fills in again every time you open it for a different record. This module makes
 * that form behave like the other admin forms: if you typed something and try to close the
 * pop-up, you are asked Save / Discard / Stay, and a copy of your typing is kept on this
 * device in case the browser closes (offered back as "Restore" next time you open the same record).
 *
 * DETAILED: the form is armed once at page load (form[data-unsaved]) with an empty baseline, which
 * would make a freshly filled form look changed. So the page calls `guard.opened(recordId)` AFTER
 * it has filled the form and BEFORE it shows the pop-up: that re-takes the baseline (rebaseline),
 * starts a draft under the key `<scope>:<recordId|new>` (re-keyed on every open, so a draft of
 * person 5 can never land on person 9) and offers a saved draft back. Rows added by JavaScript
 * (links, aliases, credits) are rebuilt before a draft is restored (`rows`).
 * Closing (Escape, backdrop, the X) is intercepted while the form is dirty.
 *
 * @see https://getbootstrap.com/docs/5.3/components/modal/#events
 * @see https://getbootstrap.com/docs/5.3/components/offcanvas/#events
 */
/* No imports on purpose: the admin footer loads unsaved-changes.js with a ?v= cache-buster, so importing
   it here by plain path would load a SECOND copy with its own separate registry. This module reads the
   one live copy through window.iHymnsUnsaved / window.iHymnsLocalDraft, which the footer's copy sets. */
const U = () => (typeof window !== 'undefined' && window.iHymnsUnsaved) || {};
const D = () => (typeof window !== 'undefined' && window.iHymnsLocalDraft) || {};
const rebaseline = (f) => { if (U().rebaseline) U().rebaseline(f); };
const askSaveDiscardStay = () => (U().askSaveDiscardStay ? U().askSaveDiscardStay() : Promise.resolve('stay'));
const isFormDirty = (f) => (U().isFormDirty ? !!U().isFormDirty(f) : false);

/** Make sure every row a draft mentions exists before the values are put back. `rows`: [{ re|name, add }] */
export function rebuildRows(draft, form, rows = []) {
    for (const spec of rows) {
        if (typeof spec.add !== 'function') continue;
        const names = () => Array.from(form.elements || []).map((el) => el.name).filter(Boolean);
        if (spec.re) {
            const wanted = new Set();
            for (const e of draft.entries) { const m = String(e.key).match(spec.re); if (m) wanted.add(m[1]); }
            for (let guard = 0; guard < 100; guard++) {
                const have = new Set();
                for (const n of names()) { const m = n.match(spec.re); if (m) have.add(m[1]); }
                if ([...wanted].every((w) => have.has(w))) break;
                spec.add();
            }
        } else if (spec.name) {
            const wanted = draft.entries.filter((e) => e.key === spec.name || String(e.key).startsWith(spec.name + '#')).length;
            let have = names().filter((n) => n === spec.name).length;
            for (let guard = 0; guard < 100 && have < wanted; guard++) { spec.add(); have = names().filter((n) => n === spec.name).length; }
        }
    }
}

/**
 * Attach to one form inside one Bootstrap modal or offcanvas.
 * opts: { scope, kind: 'modal'|'offcanvas', rows?: [...], userId?, storage?, win? }
 * Returns { opened(recordId), isDirtyNow() }.
 */
export function attachEditGuard(form, surface, opts = {}) {
    const win = opts.win || (typeof window !== 'undefined' ? window : null);
    const scope = opts.scope || 'record';
    const evName = opts.kind === 'offcanvas' ? 'offcanvas' : 'modal';
    const doc = form.ownerDocument;
    /* literal event names (tests/test-event-names.js reads them from the source) */
    const EV = evName === 'modal'
        ? { hide: 'hide.bs.modal', hidden: 'hidden.bs.modal', shown: 'shown.bs.modal' }
        : { hide: 'hide.bs.offcanvas', hidden: 'hidden.bs.offcanvas', shown: 'shown.bs.offcanvas' };
    let draft = null;
    let record = 'new';
    let closing = false;

    const userId = () => {
        if (typeof opts.userId === 'number') return opts.userId;
        try { return parseInt(JSON.parse((doc.getElementById('ihymns-save-policy') || {}).textContent || '{}').userId, 10) || 0; } catch (_e) { return 0; }
    };
    const storage = () => opts.storage || (() => { try { return win.localStorage; } catch (_e) { return null; } })();
    const dirtyNow = () => isFormDirty(form);
    const instance = () => {
        const B = win && win.bootstrap;
        if (!B) return null;
        return evName === 'modal' ? B.Modal.getInstance(surface) : B.Offcanvas.getInstance(surface);
    };
    const stopDraft = () => { if (draft) { draft.stop(); draft = null; } };

    surface.addEventListener(EV.hide, (e) => {
        if (closing || !dirtyNow()) return;
        e.preventDefault();
        askSaveDiscardStay().then((choice) => {
            if (choice === 'stay') return;
            if (choice === 'discard') {
                if (draft) draft.remove();
                stopDraft();
                rebaseline(form);
                closing = true;
                const inst = instance();
                if (inst) inst.hide();
                closing = false;
                return;
            }
            if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
        });
    });
    surface.addEventListener(EV.hidden, () => { stopDraft(); rebaseline(form); });
    surface.addEventListener(EV.shown, () => { if (!draft || !draft.hasBanner) rebaseline(form); });

    return {
        opened(recordId) {
            record = recordId ? String(recordId) : 'new';
            stopDraft();
            rebaseline(form);
            const uid = userId();
            const st = storage();
            if (uid && st) {
                draft = D().trackDraft ? D().trackDraft(form, scope + ':' + record, {
                    storage: st, userId: uid,
                    beforeRestore: (d, f) => rebuildRows(d, f, opts.rows || []),
                }) : null;
                if (draft) draft.hasBanner = !!draft.offer();
            }
        },
        isDirtyNow: dirtyNow,
        removeDraft() { if (draft) draft.remove(); else { const st = storage(); if (st && D().removeDraft) D().removeDraft(st, userId(), scope, record); } },
    };
}

if (typeof window !== 'undefined') {
    window.iHymnsEditGuard = Object.assign(window.iHymnsEditGuard || {}, { attachEditGuard, rebuildRows });
}
