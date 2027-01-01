/**
 * iHymns — unsaved-changes.js: one registry of "things with unsaved work" (#2288)
 *
 * ELI5: every form or editor that can hold unsaved work registers itself here.
 * If anything is unsaved and you try to leave, we ask Save / Discard / Stay.
 * Closing the tab gets the browser's own warning. Ctrl/Cmd+S saves the right
 * thing. A Save button locks itself while saving so a double click cannot save twice.
 *
 * DETAILED (plan docs/plans/editor-safety-and-timezones-2286.md §2.2, D-025):
 *  - A SOURCE is { id, isDirty(), save():Promise<boolean>, discard(), label?, kind? }.
 *  - trackForm() builds a source from a plain form (normalised FormData snapshot
 *    versus a baseline taken when armed; rebaseline() for JS-filled forms).
 *  - armDocument() installs ONE beforeunload listener, ONE delegated link-click
 *    guard, ONE Ctrl/Cmd+S handler and the submit lock for the whole page, and arms
 *    form[data-unsaved] (data-unsaved="off" stays unarmed by design) and
 *    form[data-draft] (local drafts, local-draft.js).
 *  - Not wired into any editor yet: later phases register their sources.
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Window/beforeunload_event
 */

import { chooseDialog } from '../utils/confirm-dialog.js';
import { formatInstant } from '../utils/datetime.js';
import { trackDraft, purgeDrafts, settleSentDrafts, currentTabId } from './local-draft.js';

/** sessionStorage key holding the link a person meant to follow when they chose Save on a plain form. */
export const CONTINUE_KEY = 'ihymns_unsaved_continue';
/** How long a "continue to this link" note stays valid after a Save reload. */
export const CONTINUE_MAX_AGE_MS = 2 * 60 * 1000;
/** If a locked form is still on screen after this long (a file download, say), unlock it. */
export const LOCK_RELEASE_MS = 20000;
export const SAVE_STATES = Object.freeze(['clean', 'dirty', 'saving', 'saved', 'partial']);

const sources = new Map();
let selfSubmitting = false;
let armed = null;

/* ---------------------------------------------------------------- registry */

/** Add a source. Returns a function that removes it. */
export function registerSource(src) {
    if (!src || typeof src.id !== 'string' || typeof src.isDirty !== 'function') {
        throw new TypeError('unsaved source needs an id and isDirty()');
    }
    sources.set(src.id, src);
    return () => { if (sources.get(src.id) === src) sources.delete(src.id); };
}
export function unregisterSource(id) { sources.delete(id); }
export function dirtySources() { return Array.from(sources.values()).filter((s) => { try { return !!s.isDirty(); } catch (_e) { return false; } }); }
export function anyDirty() { return dirtySources().length > 0; }
/** Is this one form's own tracked source dirty? (false when the form is not tracked) */
export function isFormDirty(form) { return dirtySources().some((s) => s.form === form); }
/** Test helper: forget everything. */
export function _resetUnsaved() { sources.clear(); selfSubmitting = false; if (armed) { armed(); } armed = null; }

/* --------------------------------------------------------------- plain forms */

function formSnapshot(form) {
    const rows = [];
    let fd;
    try { fd = new FormData(form); } catch (_e) { return ''; }
    for (const [k, v] of fd.entries()) {
        if (k === 'csrf_token') continue;
        if (typeof v === 'string') rows.push([k, v]);
        else rows.push([k, v && v.size > 0 ? 'file:' + v.name + ':' + v.size : '']);   // a chosen file counts
    }
    return JSON.stringify(rows);
}

const baselines = new WeakMap();
let formCounter = 0;

/** Re-take the baseline (after JS filled the form in). */
export function rebaseline(form) { baselines.set(form, formSnapshot(form)); }

/**
 * Track a plain form. opts: { id, label, onSave():Promise<boolean> }. Returns the source.
 * Without onSave, save() presses the form's primary submit button and the page reloads as normal.
 */
export function trackForm(form, opts = {}) {
    rebaseline(form);
    /* The attribute, not `form.id`: a form with a field named "id" gives that FIELD back for `form.id` (#2570).
       https://developer.mozilla.org/en-US/docs/Web/API/HTMLFormElement/elements#issues_with_naming_elements */
    const id = opts.id || form.getAttribute('id') || 'form-' + (++formCounter);
    const src = {
        id,
        kind: 'form',
        label: opts.label || form.getAttribute('data-unsaved-label') || '',
        form,
        hasOnSave: typeof opts.onSave === 'function',
        isDirty: () => formSnapshot(form) !== baselines.get(form),
        save: async () => {
            if (typeof opts.onSave === 'function') { return !!(await opts.onSave()); }
            const submitter = form.querySelector('[type="submit"]');
            selfSubmitting = true;
            if (typeof form.requestSubmit === 'function') form.requestSubmit(submitter || undefined); else form.submit();
            return true;
        },
        discard: () => { form.reset(); rebaseline(form); },
    };
    registerSource(src);
    return src;
}

/* ------------------------------------------------------------------ dialogs */

const CHOICES = [
    { id: 'save', label: 'Save', primary: true },
    { id: 'discard', label: 'Discard', danger: true },
    { id: 'stay', label: 'Stay' },
];

/** Ask Save / Discard / Stay. Resolves 'save' | 'discard' | 'stay'. */
export function askSaveDiscardStay(extra = '') {
    const names = dirtySources().map((s) => s.label).filter(Boolean);
    if (plainDirty().length > 1) {
        /* Several plain forms each reload the page when saved, and the last reload cancels the others,
           so Save is not offered: save one card at a time (#2288). */
        const all = plainDirty().map((s) => s.label || s.id).join(', ');
        return chooseDialog({
            title: 'You have unsaved changes in more than one place',
            body: 'Save one card at a time: ' + all + '. Go back, save one, then the next. Or throw them all away, or stay on this page.' + extra,
            choices: CHOICES.filter((c) => c.id !== 'save'),
        });
    }
    return chooseDialog({
        title: 'You have unsaved changes',
        body: (names.length ? names.join(', ') + '. ' : '') + 'Save them, throw them away, or stay on this page?' + extra,
        choices: CHOICES,
    });
}

/** Dirty plain forms: the ones whose Save reloads the page. */
function plainDirty() { return dirtySources().filter((s) => s.kind === 'form' && !s.hasOnSave); }

/** Save every dirty source, one at a time (page-reloading forms last, and never more than one). True only if all succeeded. */
async function saveAll() {
    const plain = plainDirty();
    if (plain.length > 1) return false;   // refused: the dialog already told the person to save one at a time
    const ordered = dirtySources().sort((a, b) => (plain.includes(a) ? 1 : 0) - (plain.includes(b) ? 1 : 0));
    for (const s of ordered) {
        let okay = false;
        try { okay = !!(await s.save()); } catch (_e) { okay = false; }
        if (!okay) return false;
    }
    return true;
}
function discardAll() { for (const s of dirtySources()) { try { s.discard(); } catch (_e) { /* ignore */ } } }

/**
 * Run `fn` now if nothing is unsaved; otherwise ask first. Save then runs fn when the save worked
 * (a plain form's save reloads the page instead, so fn is not run); Discard runs fn after throwing away; Stay does nothing.
 * Resolves true when fn ran.
 */
export async function guardAction(fn) {
    if (!anyDirty()) { await fn(); return true; }
    const choice = await askSaveDiscardStay();
    if (choice === 'stay') return false;
    if (choice === 'discard') { discardAll(); await fn(); return true; }
    const plain = dirtySources().some((s) => s.kind === 'form' && !s.hasOnSave);
    if (plain) { await saveAll(); return false; }
    if (await saveAll()) { await fn(); return true; }
    return false;
}

/* ------------------------------------------------------------------ status */

const lastText = new WeakMap();

/** Write the save-state label into `el`, only when the words change. */
export function renderSaveStatus(el, state, at) {
    if (!el) return;
    let text;
    if (state === 'dirty') text = 'Unsaved changes';
    else if (state === 'saving') text = 'Saving…';
    else if (state === 'partial') text = 'Some changes were not saved';
    else if (state === 'saved') {
        const f = at === undefined ? null : formatInstant(at / 1000, { style: 'compact' });
        text = f ? 'Saved ' + f.text : 'Saved';
    } else text = 'All changes saved';
    if (lastText.get(el) === text) return;
    lastText.set(el, text);
    el.textContent = text;
    if (!el.getAttribute('role')) el.setAttribute('role', 'status');
    el.setAttribute('data-save-state', SAVE_STATES.includes(state) ? state : 'clean');
}

/* --------------------------------------------------------------- save lock */

/** Lock a button while an async save runs. Returns the save's result; unlocks afterwards. */
export async function withSaveLock(button, asyncFn) {
    if (button && button.disabled) return false;
    const label = button ? button.innerHTML : '';
    if (button) { button.disabled = true; button.textContent = 'Saving…'; button.setAttribute('aria-busy', 'true'); }
    try { return await asyncFn(); }
    finally {
        if (button) { button.innerHTML = label; button.disabled = false; button.removeAttribute('aria-busy'); }
    }
}

const locked = new WeakMap();   // form → saved button labels

function lockForm(form, submitter) {
    if (locked.has(form)) return false;
    if (submitter && submitter.name) {
        const h = form.ownerDocument.createElement('input');
        h.type = 'hidden'; h.name = submitter.name; h.value = submitter.value; h.setAttribute('data-save-lock', '');
        form.appendChild(h);
    }
    const saved = [];
    for (const b of Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])'))) {
        saved.push([b, b.innerHTML, b.disabled]);
        b.disabled = true;
        if (b === submitter && b.tagName === 'BUTTON') b.textContent = 'Saving…';
    }
    locked.set(form, saved);
    return true;
}
function unlockForm(form) {
    const saved = locked.get(form);
    if (!saved) return;
    for (const [b, html, dis] of saved) { b.innerHTML = html; b.disabled = dis; }
    for (const h of Array.from(form.querySelectorAll('input[data-save-lock]'))) h.remove();
    locked.delete(form);
}

/* ------------------------------------------------------------------ arming */

/** Pick the source Ctrl/Cmd+S should save. */
export function pickSaveSource(activeEl) {
    const all = Array.from(sources.values());
    const inForm = all.find((s) => s.form && activeEl && s.form.contains(activeEl));
    if (inForm) return inForm;
    const dirty = dirtySources();
    if (dirty.length === 1) return dirty[0];
    return all.find((s) => s.kind === 'editor') || null;
}

function sameOriginLink(a, win) {
    if (!a || !a.href || a.target === '_blank' || a.hasAttribute('download')) return false;
    const raw = a.getAttribute('href') || '';
    if (raw === '' || raw.startsWith('#') || /^(javascript|mailto|tel):/i.test(raw)) return false;
    try {
        const u = new URL(a.href, win.location.href);
        if (u.origin !== win.location.origin) return false;
        return !(u.pathname === win.location.pathname && u.search === win.location.search && u.hash !== '');
    } catch (_e) { return false; }
}

/** Can the person see this element? A box that is hidden, or sits in a closed pop-up, is not an error on screen. */
function isShown(el) {
    /* The browser's own answer where it has one: it also knows what the style sheets hide.
       https://developer.mozilla.org/en-US/docs/Web/API/Element/checkVisibility */
    if (typeof el.checkVisibility === 'function') return el.checkVisibility();
    for (let n = el; n; n = n.parentElement) {
        if (n.hidden || n.style.display === 'none' || n.classList.contains('d-none')) return false;
        if (!n.classList.contains('show') && ['modal', 'offcanvas', 'collapse'].some((c) => n.classList.contains(c))) return false;
    }
    return true;
}

/**
 * After a Save-from-a-link-prompt reload, carry on to the link that was clicked. One-shot, same-origin path only,
 * expires after two minutes, and not when the page came back showing an error (the person must see it).
 * Error boxes the person cannot see (an empty one waiting inside a pop-up, say) do not count.
 */
export function resumeContinue(win = window) {
    let raw = null;
    try { raw = win.sessionStorage.getItem(CONTINUE_KEY); win.sessionStorage.removeItem(CONTINUE_KEY); } catch (_e) { return false; }
    if (!raw) return false;
    let note; try { note = JSON.parse(raw); } catch (_e) { return false; }
    if (!note || typeof note.to !== 'string' || !Number.isFinite(note.at) || Date.now() - note.at > CONTINUE_MAX_AGE_MS) return false;
    if (!/^\/(?!\/)/.test(note.to)) return false;   // a path on this site only
    const errors = Array.from(win.document.querySelectorAll('.alert-danger, .is-invalid, [role="alert"]'));
    if (anyDirty() || errors.some(isShown)) return false;
    try { selfSubmitting = true; win.location.assign(note.to); } catch (_e) { return false; }
    return true;
}

/**
 * Install the page-wide listeners and arm the marked forms. Safe to call twice
 * (the second call does nothing). Returns a disarm function.
 */
export function armDocument(doc = document, win = window, { toast = null, userId = 0, storage = null, lockReleaseMs = LOCK_RELEASE_MS } = {}) {
    if (armed) return armed;
    const cleanups = [];
    const on = (t, ev, fn, o) => { t.addEventListener(ev, fn, o); cleanups.push(() => t.removeEventListener(ev, fn, o)); };

    on(win, 'beforeunload', (e) => {
        if (selfSubmitting || !anyDirty()) return;
        e.preventDefault();
        e.returnValue = '';
    });

    on(doc, 'click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || !anyDirty() || !sameOriginLink(a, win)) return;
        e.preventDefault();
        const href = a.href;
        const go = () => { selfSubmitting = true; win.location.assign(href); };
        askSaveDiscardStay().then(async (choice) => {
            if (choice === 'stay') return;
            if (choice === 'discard') { discardAll(); go(); return; }
            const plain = dirtySources().some((s) => s.kind === 'form' && !s.hasOnSave);
            if (plain) {
                try { const u = new URL(href, win.location.href);
                    win.sessionStorage.setItem(CONTINUE_KEY, JSON.stringify({ to: u.pathname + u.search + u.hash, at: Date.now() })); } catch (_e) { /* ignore */ }
                await saveAll();
                return;
            }
            if (await saveAll()) go();
        });
    }, true);

    on(doc, 'keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey) || e.altKey || String(e.key).toLowerCase() !== 's') return;
        e.preventDefault();
        const src = pickSaveSource(doc.activeElement);
        if (!src) {
            const msg = 'Press Save on the form you changed.';
            if (toast) toast(msg); else if (win.iHymnsToast) win.iHymnsToast.show(msg, 'info');
            return;
        }
        Promise.resolve(src.save()).catch(() => {});
    });

    /* The browser itself refused a save (an empty required box, say): nothing is leaving
       the page, so warn again, and forget the "go to this link after saving" note (#2579).
       `invalid` does not bubble, hence the capture phase.
       https://developer.mozilla.org/en-US/docs/Web/API/HTMLInputElement/invalid_event */
    on(doc, 'invalid', () => {
        selfSubmitting = false;
        try { win.sessionStorage.removeItem(CONTINUE_KEY); } catch (_e) { /* ignore */ }
    }, true);

    on(doc, 'submit', (e) => {
        const form = e.target;
        if (!form || !form.matches || !form.matches('form[data-unsaved]:not([data-unsaved="off"])')) return;
        if (e.defaultPrevented) return;
        if (locked.has(form)) { e.preventDefault(); return; }   // second submit refused
    }, true);

    /* The lock is taken in the BUBBLE phase, after the form's own handlers have run: a handler that
       cancels the submit (to save by script) must leave the form usable and the leave-warning on. */
    on(doc, 'submit', (e) => {
        const form = e.target;
        if (!form || !form.matches || !form.matches('form[data-unsaved]:not([data-unsaved="off"])')) return;
        if (e.defaultPrevented || locked.has(form)) return;
        const sub = e.submitter || null;
        const tgt = ((sub && sub.getAttribute && sub.getAttribute('formtarget')) || form.getAttribute('target') || '').toLowerCase();
        if (tgt && tgt !== '_self') return;   // opens elsewhere: this page stays, nothing to lock
        selfSubmitting = true;
        lockForm(form, sub);
        /* A download keeps this page on screen. If it is still here, give the form back. */
        win.setTimeout(() => { if (locked.has(form)) { unlockForm(form); selfSubmitting = false; } }, lockReleaseMs);
    });

    on(win, 'pageshow', (e) => {
        if (!e.persisted) return;
        selfSubmitting = false;
        for (const f of Array.from(doc.querySelectorAll('form'))) unlockForm(f);
    });

    for (const f of Array.from(doc.querySelectorAll('form[data-unsaved]:not([data-unsaved="off"])'))) trackForm(f);

    const st = storage || (() => { try { return win.localStorage; } catch (_e) { return null; } })();
    if (st) {
        purgeDrafts(st, userId);
        /* Review S4: drafts "sent" with a form submit are settled HERE, once, on the first page load after. */
        settleSentDrafts(st, userId, doc, currentTabId(win));
        for (const f of Array.from(doc.querySelectorAll('form[data-draft]:not([data-draft="off"])'))) {
            if (!userId) continue;
            trackDraft(f, f.getAttribute('data-draft'), { storage: st, userId }).offer();
        }
    }

    resumeContinue(win);

    armed = () => { for (const c of cleanups) c(); armed = null; };
    return armed;
}

if (typeof window !== 'undefined') {
    window.iHymnsUnsaved = Object.assign(window.iHymnsUnsaved || {}, {
        registerSource, unregisterSource, trackForm, rebaseline, guardAction, anyDirty, isFormDirty, askSaveDiscardStay, renderSaveStatus, withSaveLock, armDocument,
    });
}
