/**
 * iHymns — shared confirm and Save/Discard/Stay dialogs
 * (#2288, #2289 / D-025 items 4 and 7; plan docs/plans/editor-safety-and-timezones-2286.md §2.5)
 *
 * ONE place that asks a person "are you sure?". Every page that wants to
 * confirm something calls this instead of the browser's native confirm()
 * (rule #22: extract once, reuse). Plain-English summary: it puts up a small
 * Bootstrap pop-up with two or three buttons and gives you back the answer.
 *
 *   confirmDialog({title, body, confirmLabel, cancelLabel, danger}) -> Promise<boolean>
 *   chooseDialog({title, body, choices})                            -> Promise<choiceId>
 *   installConfirmDelegation(root)   makes `data-confirm="…"` work on forms,
 *                                    buttons and links without any page script.
 *
 * Safety rules built in:
 *   - The harmless button (Cancel / Stay) gets focus, so a stray Enter never
 *     deletes anything. Escape and a click on the backdrop mean "cancel".
 *   - Text goes in with textContent, never innerHTML, so a title or a song name
 *     inside the message cannot inject markup.
 *   - Focus goes back to whatever had it before the dialog opened. Asked from inside
 *     another pop-up, that one holds focus (and Escape) again afterwards.
 *   - If Bootstrap is not on the page the module falls back to the browser's
 *     own confirm(). That fallback is the ONLY native confirm() in the tree
 *     (guarded by tests/test-no-native-dialogs.js: any other live confirm( in the web
 *     tree fails the build).
 *
 * Type-to-confirm modals (songbooks, users, setup-database, …) are separate on
 * purpose and stay as they are (D-025: "type-to-confirm stays").
 *
 * Docs: https://getbootstrap.com/docs/5.3/components/modal/
 *       https://www.w3.org/WAI/ARIA/apg/patterns/alertdialog/
 */

/** One-shot flag name set on an element whose confirmation was just granted. */
const BYPASS_FLAG = '__ihymnsConfirmBypass';

/** The Bootstrap modal class, or null when Bootstrap is not loaded. */
function bootstrapModal() {
    const b = (typeof window !== 'undefined' && window.bootstrap) ? window.bootstrap : null;
    return b && typeof b.Modal === 'function' ? b.Modal : null;
}

/**
 * Bootstrap does not stack pop-ups: ours switched off the one underneath's hold on
 * keyboard focus and let the page behind scroll again. Put both back, or Tab walks
 * the page behind it and Escape does nothing. `_focustrap` is Bootstrap's own
 * (pinned) part: there is no public call. Without it only the focus hold is lost.
 * https://getbootstrap.com/docs/5.3/components/modal/#how-it-works
 */
function holdAgain(under) {
    if (!under.isConnected || !under.classList.contains('show')) { return; }
    const doc = under.ownerDocument;
    doc.body.classList.add('modal-open');
    doc.body.style.overflow = 'hidden';
    const trap = bootstrapModal()?.getInstance?.(under)?._focustrap;
    if (trap) { trap.deactivate(); trap.activate(); }
}

/**
 * Build and show a modal, resolve with the id of the button pressed (or
 * `cancelId` when dismissed by Escape / backdrop / close).
 *
 * @param {{title:string, body:string, buttons:Array<{id:string,label:string,kind:string}>, safeId:string, cancelId:string}} spec
 * @returns {Promise<string>}
 */
function showModal(spec) {
    const Modal = bootstrapModal();
    const doc = document;
    const trigger = doc.activeElement;
    /* A pop-up already open, if this question is asked from inside one (#2570). */
    const under = Array.from(doc.querySelectorAll('.modal.show')).pop() || null;

    return new Promise((resolve) => {
        const uid = 'ihymns-dlg-' + Math.random().toString(36).slice(2, 9);
        const root = doc.createElement('div');
        root.className = 'modal fade';
        root.tabIndex = -1;
        root.setAttribute('role', 'alertdialog');
        root.setAttribute('aria-modal', 'true');
        root.setAttribute('aria-labelledby', uid + '-title');
        root.setAttribute('aria-describedby', uid + '-body');

        const dialog = doc.createElement('div');
        dialog.className = 'modal-dialog modal-dialog-centered';
        const content = doc.createElement('div');
        content.className = 'modal-content';

        const header = doc.createElement('div');
        header.className = 'modal-header';
        const h = doc.createElement('h2');
        h.className = 'modal-title fs-5';
        h.id = uid + '-title';
        h.textContent = spec.title;
        header.appendChild(h);

        const body = doc.createElement('div');
        body.className = 'modal-body';
        body.id = uid + '-body';
        body.textContent = spec.body;
        /* Keep the line breaks in a multi-line warning (#2289, P13c). */
        body.style.whiteSpace = 'pre-line';

        const footer = doc.createElement('div');
        footer.className = 'modal-footer';

        let result = spec.cancelId;
        let safeButton = null;
        for (const b of spec.buttons) {
            const btn = doc.createElement('button');
            btn.type = 'button';
            btn.className = 'btn ' + b.kind;
            btn.dataset.choice = b.id;
            btn.textContent = b.label;
            if (b.id === spec.safeId) safeButton = btn;
            footer.appendChild(btn);
        }

        content.append(header, body, footer);
        dialog.appendChild(content);
        root.appendChild(dialog);
        doc.body.appendChild(root);

        const finish = () => {
            root.remove();
            if (under) { holdAgain(under); }
            if (trigger && typeof trigger.focus === 'function' && doc.contains(trigger)) {
                try { trigger.focus(); } catch (_) { /* element may be gone */ }
            }
            resolve(result);
        };

        const modal = new Modal(root);
        footer.addEventListener('click', (e) => {
            const btn = e.target instanceof Element ? e.target.closest('button[data-choice]') : null;
            if (!btn) return;
            result = btn.dataset.choice;
            modal.hide();
        });
        root.addEventListener('shown.bs.modal', () => { if (safeButton) safeButton.focus(); });
        root.addEventListener('hidden.bs.modal', () => {
            if (typeof modal.dispose === 'function') modal.dispose();
            finish();
        });
        modal.show();
    });
}

/**
 * Ask a yes/no question.
 *
 * @param {{title?:string, body?:string, confirmLabel?:string, cancelLabel?:string, danger?:boolean}} [opts]
 * @returns {Promise<boolean>} true only when the person pressed the confirm button
 */
export function confirmDialog(opts = {}) {
    const {
        title = 'Are you sure?',
        body = '',
        confirmLabel = 'Delete',
        cancelLabel = 'Cancel',
        danger = true,
    } = opts;

    if (!bootstrapModal()) {
        /* Bootstrap missing: the one allowed native fallback. */
        return Promise.resolve(window.confirm(body ? title + '\n\n' + body : title));
    }
    return showModal({
        title, body,
        buttons: [
            { id: 'cancel', label: cancelLabel, kind: 'btn-secondary' },
            { id: 'confirm', label: confirmLabel, kind: danger ? 'btn-danger' : 'btn-primary' },
        ],
        safeId: 'cancel',
        cancelId: 'cancel',
    }).then((id) => id === 'confirm');
}

/**
 * Offer several choices (typically Save / Discard / Stay).
 *
 * Choice shape: {id, label, primary?, danger?}. The id 'stay' is the safe,
 * default one: Escape and a backdrop click resolve to it, and it gets focus.
 * If no 'stay' choice is given, the LAST one is treated as the safe one.
 *
 * @param {{title?:string, body?:string, choices:Array<{id:string,label:string,primary?:boolean,danger?:boolean}>}} opts
 * @returns {Promise<string>} the id pressed ('stay' when dismissed)
 */
export function chooseDialog(opts) {
    const { title = 'Unsaved changes', body = '', choices = [] } = opts || {};
    const list = choices.length ? choices : [{ id: 'stay', label: 'Stay' }];
    const safeId = (list.find((c) => c.id === 'stay') || list[list.length - 1]).id;

    if (!bootstrapModal()) {
        /* Fallback: OK = the primary choice, Cancel = stay. */
        const primary = list.find((c) => c.primary) || list[0];
        return Promise.resolve(window.confirm(body ? title + '\n\n' + body : title) ? primary.id : safeId);
    }
    return showModal({
        title, body,
        buttons: list.map((c) => ({
            id: c.id,
            label: c.label,
            kind: c.danger ? 'btn-outline-danger' : (c.primary ? 'btn-primary' : 'btn-secondary'),
        })),
        safeId,
        cancelId: safeId,
    });
}

/**
 * Make `data-confirm="message"` work without page script:
 *   <form data-confirm="Delete this?">…</form>        asked on submit
 *   <button data-confirm="…">, <a data-confirm="…">   asked on click
 * Optional companions: data-confirm-title, data-confirm-label, data-confirm-safe="1"
 * (non-destructive, primary-coloured button).
 *
 * On OK the original action is repeated once with a one-shot bypass flag, so
 * the page's own handlers and the submitter's name/value still apply.
 *
 * @param {Document|HTMLElement} [root]
 * @returns {() => void} a function that removes the listeners
 */
export function installConfirmDelegation(root = document) {
    const optsFor = (el) => ({
        title: el.getAttribute('data-confirm-title') || 'Are you sure?',
        body: el.getAttribute('data-confirm') || '',
        confirmLabel: el.getAttribute('data-confirm-label') || 'Delete',
        danger: el.getAttribute('data-confirm-safe') !== '1',
    });

    const onSubmit = (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
        if (form[BYPASS_FLAG]) { form[BYPASS_FLAG] = false; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        const submitter = e.submitter || null;
        confirmDialog(optsFor(form)).then((ok) => {
            if (!ok) return;
            form[BYPASS_FLAG] = true;
            if (typeof form.requestSubmit === 'function') form.requestSubmit(submitter || undefined);
            else form.submit();
        });
    };

    const onClick = (e) => {
        const t = e.target instanceof Element ? e.target : null;
        const el = t ? t.closest('[data-confirm]') : null;
        /* A form's own data-confirm is handled on submit, not on a click inside it. */
        if (!el || el instanceof HTMLFormElement) return;
        if (el[BYPASS_FLAG]) { el[BYPASS_FLAG] = false; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        confirmDialog(optsFor(el)).then((ok) => {
            if (!ok) return;
            el[BYPASS_FLAG] = true;
            el.click();
        });
    };

    root.addEventListener('submit', onSubmit, true);
    root.addEventListener('click', onClick, true);
    return () => {
        root.removeEventListener('submit', onSubmit, true);
        root.removeEventListener('click', onClick, true);
    };
}
