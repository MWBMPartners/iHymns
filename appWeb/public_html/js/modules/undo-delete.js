/**
 * iHymns — Undo for deletes (#2289 / D-025 item 9; plan docs/plans/editor-safety-and-timezones-2286.md §2.6)
 *
 * ELI5: when someone deletes a musician, tune, publisher, link or credit, the
 * thing disappears from the screen and a message appears: "Deleted … Undo".
 * For ten seconds nothing has really happened. Press Undo and it comes back.
 * Do nothing and, when the ten seconds are up, the delete is carried out for
 * real. If the browser crashes or the computer loses power in those ten seconds,
 * the delete simply never happens, which is the safe way to fail.
 *
 * Two kinds of delete use this ONE module (rule #22):
 *   - SERVER deletes (a musician, tune or publisher row): nothing is sent until
 *     the ten seconds are up (or the person leaves the page, which sends it at
 *     once with `keepalive` so it is not lost). Registry deletes keep their
 *     confirm step in front: this module only adds the Undo window after it.
 *   - LOCAL deletes (a link or a credit inside an editor): the row is only
 *     removed from the screen / the waiting list. Nothing is sent now or later
 *     by this module, because the editor's own Save sends it. Undo puts the row
 *     back where it was.
 *
 *   deferDelete(opts, deps)         the core: hide, offer Undo, commit or restore
 *   removeWithUndo(el, opts, deps)  local delete of one element, with Undo
 *   postRegistryDelete(url, fd, o)  the background POST used by the three pages
 *   registryDelete(form, opts)      what the three pages' delete forms call
 *
 * Also exposed as window.iHymnsUndo for classic (non-module) page scripts.
 *
 * Safety rules built in:
 *   - Hidden rows are hidden with a CSS class (not a style a page filter could
 *     reset), and put back exactly as they were.
 *   - If the toast cannot be shown (Bootstrap missing), a SERVER delete is sent
 *     at once instead of leaving an invisible row waiting with no way to undo.
 *   - A failed delete puts the row back and says so. The caller branches on the
 *     HTTP status (rule #35); the server's sentence is only shown to the person.
 *   - Text goes into the toast with textContent (toast.js), never as HTML.
 *
 * Docs: https://developer.mozilla.org/docs/Web/API/Window/pagehide_event
 *       https://developer.mozilla.org/docs/Web/API/Request/keepalive
 */

/** How long the Undo message stays, and how long a server delete waits (ms). */
export const UNDO_WINDOW_MS = 10000;

/** Class that hides an element while its delete is waiting. */
export const HIDDEN_CLASS = 'ihymns-undo-hidden';

let styleAdded = false;
/** Add the one rule that hides waiting rows (once per page). */
function ensureStyle(doc) {
    if (styleAdded || !doc || !doc.head) return;
    const st = doc.createElement('style');
    st.textContent = '.' + HIDDEN_CLASS + '{display:none !important;}';
    doc.head.appendChild(st);
    styleAdded = true;
}

function toList(elements) {
    if (!elements) return [];
    return (Array.isArray(elements) ? elements : [elements]).filter(Boolean);
}

/**
 * Hide the elements, offer Undo, and later commit (server) or just let go (local).
 *
 * @param {object}   o
 * @param {string}   o.label          what was deleted, in plain words: `tune "Old Hundredth"`
 * @param {Element|Element[]} [o.elements]  rows to hide while waiting (server deletes)
 * @param {Function} [o.commit]       ({keepalive}) => Promise<boolean|{ok:boolean,message?:string}>.
 *                                    Omit for a LOCAL delete (nothing is ever sent from here).
 * @param {Function} [o.restore]      called when the delete is undone or fails (put the row back)
 * @param {Function} [o.onCommitted]  called after a server delete really happened
 * @param {string}   [o.verb='Deleted']  the word in "Deleted … Undo"
 * @param {number}   [o.windowMs]     override the ten seconds (tests)
 * @param {object}   [deps]           {win, toast, setTimer, clearTimer} for tests
 * @returns {{undo:()=>boolean, commitNow:(keepalive?:boolean)=>Promise<void>, state:()=>string}}
 */
export function deferDelete(o, deps = {}) {
    const win = deps.win || (typeof window !== 'undefined' ? window : null);
    const doc = win ? win.document : null;
    const toast = deps.toast || (win && win.iHymnsToast) || null;
    const setT = deps.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const clearT = deps.clearTimer || ((t) => clearTimeout(t));
    const label = String(o.label || 'item');
    const verb = String(o.verb || 'Deleted');
    const windowMs = Number.isFinite(o.windowMs) ? o.windowMs : UNDO_WINDOW_MS;
    const local = typeof o.commit !== 'function';
    const els = toList(o.elements);

    let state = 'pending';   // pending | committing | done | undone | failed | kept
    let timer = null;
    let toastInstance = null;

    ensureStyle(doc);
    els.forEach((el) => el.classList.add(HIDDEN_CLASS));
    const unhide = () => els.forEach((el) => el.classList.remove(HIDDEN_CLASS));

    function pagehide() { commitNow(true); }
    function detach() {
        if (timer !== null) { clearT(timer); timer = null; }
        if (win && typeof win.removeEventListener === 'function') win.removeEventListener('pagehide', pagehide);
    }
    function tell(msg, type, ms) {
        if (toast && typeof toast.show === 'function') {
            try { return toast.show(msg, type, ms); } catch (_e) { return null; }
        }
        return null;
    }

    async function commitNow(keepalive) {
        if (state !== 'pending') return;
        detach();
        if (local) { state = 'kept'; return; }   // the editor's own Save sends it
        state = 'committing';
        let res;
        try { res = await o.commit({ keepalive: !!keepalive }); }
        catch (e) { res = { ok: false, message: e && e.message ? e.message : '' }; }
        const ok = res === undefined ? true : (typeof res === 'object' && res !== null ? res.ok !== false : res !== false);
        if (ok) {
            state = 'done';
            if (typeof o.onCommitted === 'function') { try { o.onCommitted(res); } catch (_e) { /* tidy-up only */ } }
            const said = res && typeof res === 'object' && res.message ? res.message : '';
            if (said && !keepalive) tell(said, 'success', 4000);
            return;
        }
        state = 'failed';
        unhide();
        if (typeof o.restore === 'function') { try { o.restore(); } catch (_e) { /* the page is already gone */ } }
        const why = res && typeof res === 'object' && res.message ? ' ' + res.message : '';
        tell('Could not delete ' + label + '. It has been put back.' + why, 'error', 8000);
    }

    function undo() {
        if (state !== 'pending') return false;
        detach();
        state = 'undone';
        unhide();
        if (typeof o.restore === 'function') o.restore();
        if (toastInstance && typeof toastInstance.hide === 'function') { try { toastInstance.hide(); } catch (_e) { /* already gone */ } }
        return true;
    }

    toastInstance = (toast && typeof toast.show === 'function')
        ? safeShow(toast, verb + ' ' + label + '.', 'info', windowMs, { actionLabel: 'Undo', onAction: () => { undo(); } })
        : null;

    if (!toastInstance && !local) {
        // No way to offer Undo, so do not leave a row hidden and waiting: carry the delete out now.
        commitNow(false);
        return { undo, commitNow, state: () => state };
    }

    timer = setT(() => { timer = null; commitNow(false); }, windowMs);
    if (!local && win && typeof win.addEventListener === 'function') win.addEventListener('pagehide', pagehide);
    return { undo, commitNow, state: () => state };
}

function safeShow(toast, msg, type, ms, action) {
    try { return toast.show(msg, type, ms, action) || null; } catch (_e) { return null; }
}

/**
 * Remove one element from the page with an Undo (a LOCAL delete: a link row, for
 * instance). Nothing is sent. Undo puts it back in the same place and fires a
 * bubbling `change` event, so the editor's own change tracking sees it again.
 *
 * @param {Element} el
 * @param {{label?:string, verb?:string, windowMs?:number}} [opts]
 * @param {object} [deps]
 */
export function removeWithUndo(el, opts = {}, deps = {}) {
    const parent = el.parentNode;
    const next = el.nextSibling;
    el.remove();
    return deferDelete({
        label: opts.label || 'item',
        verb: opts.verb || 'Removed',
        windowMs: opts.windowMs,
        restore: () => {
            if (!parent) return;
            parent.insertBefore(el, next && next.parentNode === parent ? next : null);
            el.dispatchEvent(new Event('change', { bubbles: true }));
        },
    }, deps);
}

/**
 * The background POST the three registry pages use. Sends the page's own delete
 * action as FormData; the page answers JSON (manage/includes/admin-json-action.php).
 * Never throws. The caller reads `status` (rule #35); `message` is for people.
 *
 * @param {string} url
 * @param {FormData} formData  a snapshot taken when the person confirmed
 * @param {{keepalive?:boolean}} [o]
 * @param {Function} [fetchFn]
 * @returns {Promise<{ok:boolean,status:number,message:string}>}
 */
export async function postRegistryDelete(url, formData, o = {}, fetchFn) {
    const f = fetchFn || (typeof fetch === 'function' ? fetch : null);
    if (!f) return { ok: false, status: 0, message: 'This browser cannot send the delete.' };
    try {
        const res = await f(url, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            keepalive: !!o.keepalive,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        });
        let body = null;
        try { body = await res.json(); } catch (_e) { body = null; }
        const message = body && typeof body === 'object' ? String(body.message || body.error || '') : '';
        return { ok: !!res.ok && !(body && body.ok === false), status: res.status, message };
    } catch (e) {
        return { ok: false, status: 0, message: e && e.message ? e.message : 'Network error.' };
    }
}

/**
 * What a registry page's delete form calls from its own `submit` listener.
 * Returns true when this module took over (the caller then calls
 * event.preventDefault()); false means "let the form submit the old way".
 *
 * @param {HTMLFormElement} form   the confirm modal's form (already confirmed by pressing its button)
 * @param {object} o
 * @param {string}   o.noun        'tune', 'publisher', 'person'
 * @param {Function} o.findRow     (id) => the table row Element, or null
 * @param {Function} o.nameOf      () => the name shown in the modal
 * @param {Element}  [o.modalEl]   the Bootstrap modal to close
 * @param {object}   [deps]
 * @returns {boolean}
 */
export function registryDelete(form, o, deps = {}) {
    const win = deps.win || (typeof window !== 'undefined' ? window : null);
    const toast = deps.toast || (win && win.iHymnsToast) || null;
    const canFetch = deps.fetch || (typeof fetch === 'function' ? fetch : null);
    if (!toast || !canFetch) return false;

    const fd = new FormData(form);   // snapshot NOW: the modal resets when it closes
    const row = o.findRow(String(fd.get('id') || ''));
    if (!row) return false;
    const name = String(o.nameOf() || '').trim();
    const url = form.getAttribute('action') || (win ? win.location.pathname : '');

    const bs = win && win.bootstrap;
    if (o.modalEl && bs && bs.Modal && typeof bs.Modal.getInstance === 'function') {
        const inst = bs.Modal.getInstance(o.modalEl);
        if (inst) inst.hide();
    }

    deferDelete({
        label: o.noun + (name ? ' \u201c' + name + '\u201d' : ''),
        elements: row,
        commit: ({ keepalive }) => postRegistryDelete(url, fd, { keepalive }, deps.fetch),
        onCommitted: () => { row.remove(); },
    }, deps);
    return true;
}

if (typeof window !== 'undefined') {
    window.iHymnsUndo = { deferDelete, removeWithUndo, postRegistryDelete, registryDelete, UNDO_WINDOW_MS };
}
