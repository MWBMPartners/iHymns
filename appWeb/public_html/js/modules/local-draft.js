/**
 * iHymns — local-draft.js: private copies of unsaved admin work (#2288)
 *
 * ELI5: while you type in an admin form we quietly keep a copy in THIS browser
 * only. If the tab dies, you get a "Restore" offer next time. The copy is never
 * sent anywhere, never holds passwords or tokens, and is thrown away when you
 * save, discard, sign out, or after seven days.
 *
 * DETAILED (plan docs/plans/editor-safety-and-timezones-2286.md §2.3, D-025):
 *  - Key: STORAGE_ADMIN_DRAFT_PREFIX + 'v1:' + userId + ':' + scope + ':' + recordKey
 *  - Value: {v:1, savedAt, page, entries:[{key, base, value}]}. `base` is the value
 *    as loaded, so a restore can say which fields someone else changed since.
 *  - Limits: 7-day expiry, 256 KB a draft, 25 drafts a user (oldest dropped).
 *    Other people's and expired drafts are purged by purgeDrafts().
 *  - Never stored: password / file / hidden inputs, one-time-code fields, names that
 *    look like secrets, anything under [data-draft="off"].
 *  - Blocked or full storage never throws: the write just reports 'blocked'.
 *
 * Every function takes the storage object as an argument (rule #35: one place
 * for the logic, trivially testable, and the sign-out sweep in
 * account-data-owner.js shares only the prefix constant).
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Web_Storage_API
 */

import { STORAGE_ADMIN_DRAFT_PREFIX } from '../constants.js';
import { formatInstant } from '../utils/datetime.js';

export const DRAFT_VERSION = 1;
export const DRAFT_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
export const DRAFT_MAX_BYTES = 256 * 1024;
export const DRAFT_MAX_PER_USER = 25;
export const DRAFT_WRITE_DELAY_MS = 1000;
/** A field whose NAME looks like this is never copied (secrets, tokens, codes). */
export const SECRET_NAME_PATTERN = /(pass|secret|token|key|otp|totp|csrf|2fa|api)/i;
const NEVER_TYPES = new Set(['password', 'file', 'hidden', 'submit', 'button', 'reset', 'image']);

/** Whole-string prefix for one person's drafts. */
export function userPrefix(userId) {
    return STORAGE_ADMIN_DRAFT_PREFIX + 'v' + DRAFT_VERSION + ':' + String(userId) + ':';
}

export function draftKey(userId, scope, recordKey) {
    return userPrefix(userId) + String(scope) + ':' + String(recordKey);
}

function draftKeys(storage) {
    const out = [];
    try {
        for (let i = 0; i < storage.length; i++) {
            const k = storage.key(i);
            if (typeof k === 'string' && k.startsWith(STORAGE_ADMIN_DRAFT_PREFIX)) out.push(k);
        }
    } catch (_e) { /* blocked storage: no drafts */ }
    return out;
}

function readRaw(storage, key) {
    try {
        const v = JSON.parse(storage.getItem(key) || 'null');
        return v && typeof v === 'object' && v.v === DRAFT_VERSION && Array.isArray(v.entries) ? v : null;
    } catch (_e) { return null; }
}

/** May this control be copied into a draft? */
export function fieldIsStorable(el) {
    if (!el || !el.name) return false;
    const tag = (el.tagName || '').toLowerCase();
    if (tag !== 'input' && tag !== 'textarea' && tag !== 'select') return false;
    const type = (el.getAttribute('type') || (tag === 'input' ? 'text' : '')).toLowerCase();
    if (NEVER_TYPES.has(type)) return false;
    if ((el.getAttribute('autocomplete') || '').toLowerCase() === 'one-time-code') return false;
    if (SECRET_NAME_PATTERN.test(el.name)) return false;
    if (typeof el.closest === 'function' && el.closest('[data-draft="off"]')) return false;
    return true;
}

/** Current value of one control in draft form: boolean (checkbox/radio), array (multi-select) or text. */
function controlValue(el) {
    const type = (el.getAttribute('type') || '').toLowerCase();
    if (type === 'checkbox' || type === 'radio') return !!el.checked;
    if (el.tagName.toLowerCase() === 'select' && el.multiple) {
        return Array.from(el.options).filter((o) => o.selected).map((o) => o.value);
    }
    return String(el.value);
}

/**
 * Entries for a form: one per storable control. A repeated name gets '#n' so
 * dynamic rows keep separate slots. `base` is filled from `bases` when given.
 */
export function snapshotForm(form, bases = null, { skipDisabled = false } = {}) {
    const seen = {};
    const out = [];
    for (const el of Array.from(form.elements || [])) {
        if (!fieldIsStorable(el)) continue;
        const n = (seen[el.name] = (seen[el.name] || 0) + 1);
        const key = n === 1 ? el.name : el.name + '#' + n;
        /* A disabled control is not sent with the form (#2408 item 8); it still counts for the '#n' numbering above. */
        if (skipDisabled && el.disabled) continue;
        const value = controlValue(el);
        /* A control that was not there when the baseline was taken (a row added since) counts as changed: base null. */
        const base = !bases ? value : (Object.prototype.hasOwnProperty.call(bases, key) ? bases[key] : null);
        out.push({ key, base, value });
    }
    return out;
}

/** Map of key → value, used as the `base` at arm time. */
export function baseMap(entries) {
    const m = {};
    for (const e of entries) m[e.key] = e.value;
    return m;
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** Only the entries that differ from `base` need keeping. */
export function changedEntries(entries) {
    return entries.filter((e) => !same(e.value, e.base));
}

/**
 * Save a draft. Returns 'ok' | 'empty' (nothing changed, so any old draft is
 * removed) | 'toolarge' | 'blocked'. Never throws.
 */
export function writeDraft(storage, userId, scope, recordKey, { page = '', entries = [] } = {}, now = Date.now()) {
    const key = draftKey(userId, scope, recordKey);
    const changed = changedEntries(entries);
    if (changed.length === 0) { removeDraft(storage, userId, scope, recordKey); return 'empty'; }
    const body = JSON.stringify({ v: DRAFT_VERSION, savedAt: now, page, entries: changed });
    if (body.length > DRAFT_MAX_BYTES) return 'toolarge';
    try {
        storage.setItem(key, body);
    } catch (_e) { return 'blocked'; }
    enforceCap(storage, userId);
    return 'ok';
}

export function readDraft(storage, userId, scope, recordKey) {
    return readRaw(storage, draftKey(userId, scope, recordKey));
}

export function removeDraft(storage, userId, scope, recordKey) {
    try { storage.removeItem(draftKey(userId, scope, recordKey)); } catch (_e) { /* nothing to do */ }
}

/** Keep at most DRAFT_MAX_PER_USER of this person's drafts; drop the oldest. */
function enforceCap(storage, userId) {
    const mine = draftKeys(storage).filter((k) => k.startsWith(userPrefix(userId)))
        .map((k) => ({ k, at: (readRaw(storage, k) || {}).savedAt || 0 }))
        .sort((a, b) => a.at - b.at);
    while (mine.length > DRAFT_MAX_PER_USER) {
        try { storage.removeItem(mine.shift().k); } catch (_e) { /* ignore */ }
    }
}

/** Every draft belonging to this person: [{key, scope, record, draft}]. */
export function listDrafts(storage, userId) {
    const prefix = userPrefix(userId);
    return draftKeys(storage).filter((k) => k.startsWith(prefix)).map((k) => {
        const rest = k.slice(prefix.length);
        const i = rest.indexOf(':');
        return { key: k, scope: i < 0 ? rest : rest.slice(0, i), record: i < 0 ? '' : rest.slice(i + 1), draft: readRaw(storage, k) };
    }).filter((d) => d.draft !== null);
}

/**
 * Housekeeping on every admin page load: remove expired or unreadable drafts and
 * every draft that belongs to someone else (shared computers). Returns the count removed.
 */
export function purgeDrafts(storage, userId, now = Date.now()) {
    /* Nobody is identified (an expired session lands on the sign-in page): we cannot tell whose
       drafts are whose, so delete NOTHING. Only the explicit signed-out sweep (clearAdminDrafts) clears
       them, so work survives a session that timed out (#2288). */
    if (!userId) return 0;
    const mine = userPrefix(userId);
    let n = 0;
    for (const k of draftKeys(storage)) {
        let drop = !k.startsWith(mine);
        if (!drop) {
            const d = readRaw(storage, k);
            drop = d === null || !Number.isFinite(d.savedAt) || now - d.savedAt > DRAFT_MAX_AGE_MS;
        }
        if (drop) { try { storage.removeItem(k); n++; } catch (_e) { /* ignore */ } }
    }
    return n;
}

/** Remove every draft of every person (the sign-out clearing). */
export function clearAdminDrafts(storage) {
    let n = 0;
    for (const k of draftKeys(storage)) { try { storage.removeItem(k); n++; } catch (_e) { /* ignore */ } }
    return n;
}

/** Which restored entries have a server value that has moved since the draft was taken? */
export function conflictingKeys(draft, currentValues) {
    return draft.entries.filter((e) => Object.prototype.hasOwnProperty.call(currentValues, e.key)
        && !same(currentValues[e.key], e.base)).map((e) => e.key);
}

/** Is this element actually on screen for the person? Hidden boxes, wizard alerts and anything inside a pop-up do not count. */
function visibleMessage(el) {
    if (typeof el.closest === 'function' && el.closest('[hidden], .d-none, [data-wiz-alert], .modal, .offcanvas, template, [aria-hidden="true"]')) return false;
    for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
        if (/display\s*:\s*none/i.test(n.getAttribute('style') || '')) return false;
    }
    return true;
}

/**
 * Did the page we just arrived on report a successful save? (#2395, review S3)
 *
 * A VISIBLE error message (.alert-danger or [data-save-failed]) means no. A visible
 * success message (.alert-success) or an explicit server marker ([data-save-confirmed],
 * optionally data-save-scope / data-save-record) means yes. Hidden boxes, wizard alerts
 * and anything inside a pop-up are ignored: real pages carry hidden error boxes that
 * would otherwise make every good save look like a failure. When `want` names the
 * draft (scope, record, the page it was sent from), a marker for another scope or record
 * does not confirm it, and a plain message only confirms a draft sent from this same page.
 */
export function saveConfirmed(doc, want = {}) {
    if (!doc || typeof doc.querySelectorAll !== 'function') return false;
    const shown = (sel) => Array.from(doc.querySelectorAll(sel)).filter(visibleMessage);
    if (shown('.alert-danger, [data-save-failed]').length) return false;
    const here = (doc.location || {}).pathname || '';
    const samePage = !want.page || !here || want.page === here;
    return shown('.alert-success, [data-save-confirmed]').some((el) => {
        const sc = el.getAttribute('data-save-scope');
        const rec = el.getAttribute('data-save-record');
        if (sc !== null || rec !== null) {
            if (sc !== null && want.scope && sc !== String(want.scope)) return false;
            if (rec !== null && want.record && String(want.record) !== 'new' && rec !== String(want.record)) return false;
            return true;
        }
        return samePage;
    });
}

/**
 * A short random id for THIS browser tab, kept in session storage (which is per tab). '' when session storage is
 * unavailable. Used to tie a "sent" mark to the tab that sent it (re-check finding 12, #2395).
 */
export function currentTabId(win) {
    try {
        const w = win || (typeof window !== 'undefined' ? window : null);
        const st = w.sessionStorage;
        /* Review round 3, item 4: a browser COPIES session storage into a tab opened from another (and into a
           duplicated tab), so the stored id alone could be shared by two tabs. The tab's own window name is the
           claim: it stays with one tab across page loads but is empty in a newly opened one. An id is kept only
           when this window carries the matching claim; otherwise a new id is made and claimed. A duplicated tab
           that also copies the window name cannot be told apart (a known limit: the effect is only that a "sent"
           mark may be settled by the wrong one of the two).
           #2408 item 9: (a) a window name that is NOT ours (a page set it for its own use) is never overwritten:
           the id is then only remembered for this page load, so a mark is not settled after a reload (the draft
           is offered back, a nuisance, never a loss). (b) A browser clears the window name when a tab goes to
           another site and back. A tab that has already been navigating (history longer than one entry) and has a
           stored id but an EMPTY name is such a tab, so it keeps its id and claims it again, instead of
           re-offering a saved draft once. A newly opened tab has a history of one entry, so it still gets its own. */
        const stored = st.getItem('ihymns_tab_id');
        const name = typeof w.name === 'string' ? w.name : '';
        if (stored && name === 'ihymns-tab:' + stored) return stored;
        if (name !== '' && !name.startsWith('ihymns-tab:')) {
            if (!tabIdMemory.has(w)) tabIdMemory.set(w, randomTabId());
            return tabIdMemory.get(w);
        }
        if (stored && name === '' && w.history && w.history.length > 1) {
            try { w.name = 'ihymns-tab:' + stored; } catch (_e) { /* cannot claim: still the same id this time */ }
            return stored;
        }
        const id = randomTabId();
        st.setItem('ihymns_tab_id', id);
        try { w.name = 'ihymns-tab:' + id; } catch (_e) { /* cannot claim: a new id every call, nothing is ever deleted wrongly */ }
        return id;
    } catch (_e) {
        return '';
    }
}

const tabIdMemory = new WeakMap();
const randomTabId = () => Math.random().toString(36).slice(2, 12) + Date.now().toString(36);

/** Remove every "sent" mark this tab put on its drafts (the page was restored, or the send did not happen). */
export function clearSentMarks(storage, userId, tabId) {
    if (!userId || !tabId) return 0;
    let n = 0;
    for (const e of listDrafts(storage, userId)) {
        if (typeof e.draft.sentAt !== 'number' || e.draft.sentTab !== tabId) continue;
        const d = e.draft; delete d.sentAt; delete d.sentTab;
        try { storage.setItem(e.key, JSON.stringify(d)); n++; } catch (_e) { /* keep as it was */ }
    }
    return n;
}

/**
 * Settle every draft that was "sent" with a form submit, ONCE, on the first page load after it
 * (review S4). A draft whose save is confirmed on this page is deleted; any other is kept and
 * offered back (its "sent" mark is removed). Never called later from an unrelated message:
 * deleting typing wrongly is data loss, offering an old draft wrongly is only a nuisance.
 * Returns { removed, kept }.
 */
export function settleSentDrafts(storage, userId, doc, tabId = currentTabId(doc && doc.defaultView)) {
    let removed = 0; let kept = 0;
    if (!userId) return { removed, kept };
    for (const e of listDrafts(storage, userId)) {
        /* Only a draft MARKED sent is ever settled (typing that was never sent is never touched). */
        if (typeof e.draft.sentAt !== 'number') continue;
        /* Re-check finding 12: "sent" belongs to the TAB that sent it. Another tab's page load must not delete
           (or un-mark) it. With no tab id (session storage blocked) nothing is ever deleted; the draft is
           offered back instead, which is only a nuisance, never a loss. */
        if (!tabId || e.draft.sentTab !== tabId) continue;
        if (saveConfirmed(doc, { scope: e.scope, record: e.record, page: e.draft.page })) {
            removeDraft(storage, userId, e.scope, e.record); removed++;
        } else {
            const d = e.draft; delete d.sentAt;
            try { storage.setItem(e.key, JSON.stringify(d)); } catch (_e) { /* keep as it was */ }
            kept++;
        }
    }
    return { removed, kept };
}

/** Put draft values back into the form's controls. Leaves it dirty; never saves. Returns the number applied. */
export function applyDraft(form, draft) {
    const byKey = {};
    for (const e of draft.entries) byKey[e.key] = e.value;
    const seen = {};
    let n = 0;
    for (const el of Array.from(form.elements || [])) {
        if (!fieldIsStorable(el)) continue;
        const c = (seen[el.name] = (seen[el.name] || 0) + 1);
        const key = c === 1 ? el.name : el.name + '#' + c;
        if (!Object.prototype.hasOwnProperty.call(byKey, key)) continue;
        const v = byKey[key];
        const type = (el.getAttribute('type') || '').toLowerCase();
        if (type === 'checkbox' || type === 'radio') el.checked = !!v;
        else if (el.tagName.toLowerCase() === 'select' && el.multiple) {
            const set = new Set(Array.isArray(v) ? v : []);
            for (const o of Array.from(el.options)) o.selected = set.has(o.value);
        } else el.value = String(v);
        n++;
        el.dispatchEvent(new Event('input', { bubbles: true }));
    }
    return n;
}

/**
 * Keep a draft of one form. `spec` is "scope:record" (the data-draft value).
 * Returns { flush(), remove(), offer(), stop() }. offer() shows the Restore banner
 * if a draft exists. Timers are injectable for tests.
 */
export function trackDraft(form, spec, { storage, userId, setTimer = setTimeout, clearTimer = clearTimeout, now = () => Date.now(), beforeRestore = null, tabId = currentTabId(form.ownerDocument && form.ownerDocument.defaultView) } = {}) {
    const i = String(spec).indexOf(':');
    const scope = i < 0 ? String(spec) : String(spec).slice(0, i);
    const record = i < 0 ? 'new' : String(spec).slice(i + 1);
    const bases = baseMap(snapshotForm(form));
    let timer = null;
    /* #2408 item 6: keys the person has changed in THIS visit. An entry from an older draft that they have not
       touched is carried forward; one they have touched (even if they put it back) is decided by the form alone. */
    const touched = new Set();
    const flush = () => {
        if (timer !== null) { clearTimer(timer); timer = null; }
        const current = snapshotForm(form, bases);
        const changedKeys = new Set(changedEntries(current).map((e) => e.key));
        for (const k of changedKeys) touched.add(k);
        const entries = current.slice();
        const old = readDraft(storage, userId, scope, record);
        if (old) {
            for (const e of old.entries) {
                if (!touched.has(e.key) && !changedKeys.has(e.key)) entries.push(e);
            }
        }
        return writeDraft(storage, userId, scope, record, { page: (form.ownerDocument.location || {}).pathname || '', entries }, now());
    };
    const onChange = (ev) => {
        /* Note which control was edited (by the same '#n' key the snapshot uses). */
        if (ev && ev.target && form.elements) {
            const seen = {};
            for (const el of Array.from(form.elements)) {
                if (!fieldIsStorable(el)) continue;
                const c = (seen[el.name] = (seen[el.name] || 0) + 1);
                if (el === ev.target) { touched.add(c === 1 ? el.name : el.name + '#' + c); break; }
            }
        }
        if (timer !== null) clearTimer(timer);
        timer = setTimer(flush, DRAFT_WRITE_DELAY_MS);
    };
    const remove = () => {
        if (timer !== null) { clearTimer(timer); timer = null; }
        removeDraft(storage, userId, scope, record);
    };
    form.addEventListener('input', onChange);
    form.addEventListener('change', onChange);
    /* #2395 — pressing Save is NOT a confirmed save: the server may refuse it, or
       send the person to sign in again. So Submit only marks the draft "sent"; it is
       settled ONCE, on the first page load after (settleSentDrafts()), or deleted when
       a caller reports a confirmed save by calling remove(). */
    const clearOwnMark = () => {
        const d = readDraft(storage, userId, scope, record);
        if (!d || typeof d.sentAt !== 'number' || d.sentTab !== tabId) return;
        delete d.sentAt; delete d.sentTab;
        try { storage.setItem(draftKey(userId, scope, record), JSON.stringify(d)); } catch (_e) { /* keep as it was */ }
    };
    const markSent = (e) => {
        /* Re-check finding 11: this runs at the END of the event's travel (window, bubble phase, below), so a
           handler that cancelled the submit (no request is sent) is seen. */
        if (e && e.defaultPrevented) return;
        /* Review round 3, item 3: a DIFFERENT form being sent in this tab means this form's earlier send did not
           lead to the page load that would settle it; drop its mark so the other form's result cannot delete it. */
        if (e && e.target !== form) { clearOwnMark(); return; }
        /* #2408 item 7: ALWAYS re-write the draft from the form as it is NOW (a row removed without a change event,
           or a value a submit handler tidied, would otherwise leave the stored copy different from what is sent). */
        flush();
        const d = readDraft(storage, userId, scope, record);
        if (!d) return;
        /* Review round 3, item 2: "sent" only when the stored draft IS what is being sent. An older draft the
           person ignored, a save that only added a file, or typing from another tab leaves entries that are not in
           this form: those must survive as an offer, never be deleted as if they had been saved. */
        const cur = {};
        /* #2408 item 8: a disabled control is not sent, so it cannot count as sent. */
        for (const c of snapshotForm(form, null, { skipDisabled: true })) cur[c.key] = c.value;
        if (!d.entries.every((en) => Object.prototype.hasOwnProperty.call(cur, en.key) && same(cur[en.key], en.value))) return;
        d.sentAt = now();
        d.sentTab = tabId;
        try { storage.setItem(draftKey(userId, scope, record), JSON.stringify(d)); } catch (_e) { /* keep the draft as it was */ }
    };
    /* A page restored from the back/forward cache never reloads, so nothing would settle a sent mark. */
    const onPageShow = (e) => { if (e && e.persisted) clearSentMarks(storage, userId, tabId); };
    const submitHost = (form.ownerDocument && form.ownerDocument.defaultView) || form.ownerDocument;
    submitHost.addEventListener('submit', markSent);
    if (submitHost.addEventListener && submitHost !== form.ownerDocument) submitHost.addEventListener('pageshow', onPageShow);
    const offer = () => {
        const d = readDraft(storage, userId, scope, record);
        if (!d) return null;
        const doc = form.ownerDocument;
        const bar = doc.createElement('div');
        bar.className = 'alert alert-warning d-flex flex-wrap gap-2 align-items-center';
        bar.setAttribute('role', 'status');
        bar.setAttribute('data-draft-banner', '');
        const clash = conflictingKeys(d, Object.fromEntries(snapshotForm(form).map((e) => [e.key, e.value])));
        const text = doc.createElement('span');
        text.textContent = 'You have unsaved changes from ' + ((formatInstant(new Date(d.savedAt).toISOString(), { style: 'readable' }) || {}).text || 'an earlier visit') + ' on this device.'
            + (clash.length ? ' Restoring will overwrite changes made since: ' + clash.join(', ') + '.' : '');
        const restore = doc.createElement('button');
        restore.type = 'button'; restore.className = 'btn btn-sm btn-primary'; restore.textContent = 'Restore';
        const del = doc.createElement('button');
        del.type = 'button'; del.className = 'btn btn-sm btn-outline-secondary'; del.textContent = 'Delete';
        restore.addEventListener('click', () => {
            if (typeof beforeRestore === 'function') { try { beforeRestore(d, form); } catch (_e) { /* rows could not be rebuilt: restore what exists */ } }
            applyDraft(form, d); bar.remove();
        });
        del.addEventListener('click', () => { remove(); bar.remove(); });
        bar.append(text, restore, del);
        form.parentNode.insertBefore(bar, form);
        return bar;
    };
    const stop = () => {
        form.removeEventListener('input', onChange);
        form.removeEventListener('change', onChange);
        submitHost.removeEventListener('submit', markSent);
        if (submitHost !== form.ownerDocument) submitHost.removeEventListener('pageshow', onPageShow);
        if (timer !== null) { clearTimer(timer); timer = null; }
    };
    return { flush, remove, offer, stop };
}

if (typeof window !== 'undefined') {
    window.iHymnsLocalDraft = Object.assign(window.iHymnsLocalDraft || {}, { clearAdminDrafts, purgeDrafts, settleSentDrafts, clearSentMarks, currentTabId, trackDraft, listDrafts, removeDraft });
}
