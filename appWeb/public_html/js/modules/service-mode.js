/**
 * iHymns — Service mode screen pieces (#2305, D-037, plan phase W2a)
 *
 * ELI5: when a worship leader runs a set list as a service, the page gets a
 * thin strip across the top ("Sunday · Song 3 of 7 · Next: Amazing Grace"),
 * a "List" button that opens the whole running order, an "End service"
 * question, and — if they wander off to another page — a "Back to service"
 * strip. This file draws those pieces. It decides nothing about WHERE the
 * person is: `setlist.js` and `service-run.js` do that.
 *
 * Detail:
 *   - Every piece is `position: fixed` on <body>, so it does NOT go away when
 *     the router swaps the page content (rule #32). `teardownServiceUi()` is
 *     therefore the FIRST statement of the render method in setlist.js on every
 *     navigation, before any early return. Every id this file creates is listed
 *     in SERVICE_OVERLAY_IDS and removed by it (tests/test-service-mode.js reads
 *     the ids from this file's own text and checks the list is complete).
 *   - A real ES module imported by setlist.js; nothing is injected as an inline
 *     script (rule #30). No network request is made here (rule #31).
 *   - Dialogs: role="dialog", focus trapped, Escape closes, focus goes back to
 *     what opened them. Every tappable thing is at least 44px (app.css).
 *
 * Guards: tests/test-service-mode.js
 */
import { escapeHtml } from '../utils/html.js';
import { LEADER_NOTE_MAX, cleanLeaderNote } from './leader-notes.js';

/** Every element id this file puts on <body>. Removed together, first, on every navigation. */
export const SERVICE_OVERLAY_IDS = ['service-top-strip', 'service-back-strip', 'service-list-sheet', 'service-end-confirm', 'service-edge-prompt', 'service-cue-card', 'service-ready-dialog', 'service-notes-dialog'];

/** Timer that hides the "press again" note; cleared with everything else. */
let edgePromptTimer = null;

/** Remove every service overlay and the body class that makes room for the strip. */
export function teardownServiceUi() {
    clearTimeout(edgePromptTimer);
    edgePromptTimer = null;
    for (const id of SERVICE_OVERLAY_IDS) document.getElementById(id)?.remove();
    document.body.classList.remove('has-service-strip');
}

/**
 * The strip across the top while a service is running.
 * @param {{text:string, onEnd:Function}} p
 */
export function renderTopStrip(p) {
    const el = document.createElement('div');
    el.id = 'service-top-strip';
    el.className = 'service-strip';
    el.setAttribute('role', 'region');
    el.setAttribute('aria-label', 'Service');
    el.innerHTML = `
        <span class="service-strip-text">${escapeHtml(p.text)}</span>
        <button type="button" class="btn btn-sm btn-outline-danger service-strip-btn" data-service-end>End service</button>`;
    el.querySelector('[data-service-end]').addEventListener('click', () => p.onEnd());
    document.body.appendChild(el);
    document.body.classList.add('has-service-strip');
}

/**
 * The thin "Back to service" strip shown on any page that is not the
 * service's current song.
 * @param {{text:string, href:string}} p
 */
export function renderBackStrip(p) {
    const el = document.createElement('div');
    el.id = 'service-back-strip';
    el.className = 'service-strip service-strip--back';
    el.setAttribute('role', 'region');
    el.setAttribute('aria-label', 'Service in progress');
    el.innerHTML = `
        <a class="service-strip-link" href="${escapeHtml(p.href)}" data-navigate="song">
            <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>
            <span class="service-strip-text">Back to service &middot; ${escapeHtml(p.text)}</span>
        </a>`;
    document.body.appendChild(el);
    document.body.classList.add('has-service-strip');
}

/**
 * Open a modal dialog on <body> with a focus trap and Escape. Returns the
 * element. Whatever had focus gets it back on close.
 * @private
 */
function openDialog(id, labelId, html, role) {
    document.getElementById(id)?.remove();
    const el = document.createElement('div');
    el.id = id;
    el.className = 'setlist-end-screen service-dialog';
    el.setAttribute('role', role);
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', labelId);
    el.innerHTML = html;
    const opener = document.activeElement;
    const close = () => {
        el.remove();
        if (opener && typeof opener.focus === 'function' && document.contains(opener)) opener.focus();
    };
    el.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
        if (e.key !== 'Tab') { e.stopPropagation(); return; }
        const btns = [...el.querySelectorAll('button, a[href]')];
        if (!btns.length) return;
        const first = btns[0], last = btns[btns.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    el.close = close;
    document.body.appendChild(el);
    return el;
}

/**
 * The List button's sheet: the whole running order, the current song marked.
 * @param {{order:Array<{id:string,title:?string,index:number}>, place:number, name:string, onPick:(slot:object)=>void,
 *          followers?:{on:boolean, onChange:(on:boolean)=>void}}} p
 *   `onReady` adds a "Ready for Worship" button that closes the sheet and calls it;
 *   `onOnePage` does the same for "Whole service on one page".
 *   `followers` adds the leader's "Show the order" switch (only passed while hosting a live session).
 */
export function openListSheet(p) {
    const rows = p.order.map((slot) => `
        <li>
            <button type="button" class="btn service-list-row${slot.index === p.place ? ' is-current' : ''}"
                    data-service-slot="${slot.index}"${slot.index === p.place ? ' aria-current="true"' : ''}>
                <span class="service-list-num">${slot.index + 1}</span>
                <span class="service-list-title">${escapeHtml(slot.title || slot.id)}</span>
            </button>
        </li>`).join('');
    const el = openDialog('service-list-sheet', 'service-list-title', `
        <div class="setlist-end-card service-list-card">
            <h2 id="service-list-title" class="h4">${escapeHtml(p.name || 'Running order')}</h2>
            <ol class="service-list" aria-label="Running order">${rows}</ol>
            ${p.followers ? `<div class="form-check form-switch service-follow-switch">
                <input class="form-check-input" type="checkbox" role="switch" id="service-show-order"${p.followers.on ? ' checked' : ''}>
                <label class="form-check-label" for="service-show-order">Show the order to people following</label>
            </div>` : ''}
            <div class="setlist-end-actions">
                ${p.onReady ? '<button type="button" class="btn btn-outline-primary setlist-end-btn" data-service-ready>Ready for Worship</button>' : ''}
                ${p.onOnePage ? '<button type="button" class="btn btn-outline-primary setlist-end-btn" data-service-onepage>Whole service on one page</button>' : ''}
                <button type="button" class="btn btn-outline-secondary setlist-end-btn" data-service-close>Close</button>
            </div>
        </div>`, 'dialog');
    el.querySelector('[data-service-close]').addEventListener('click', () => el.close());
    el.querySelector('[data-service-ready]')?.addEventListener('click', () => { el.remove(); p.onReady(); });
    el.querySelector('[data-service-onepage]')?.addEventListener('click', () => { el.remove(); p.onOnePage(); });
    el.querySelector('#service-show-order')?.addEventListener('change', (e) => p.followers.onChange(!!e.target.checked));
    el.querySelectorAll('[data-service-slot]').forEach((b) => {
        b.addEventListener('click', () => {
            const slot = p.order[parseInt(b.dataset.serviceSlot, 10)];
            el.remove();
            if (slot) p.onPick(slot);
        });
    });
    (el.querySelector('[aria-current="true"]') || el.querySelector('button'))?.focus();
}

/**
 * "End service?" — asks before ending.
 * @param {{onConfirm:Function}} p
 */
export function openEndConfirm(p) {
    const el = openDialog('service-end-confirm', 'service-end-title', `
        <div class="setlist-end-card">
            <h2 id="service-end-title" class="h4">End service?</h2>
            <p class="mb-3">Your place is remembered. You can pick the service up again from the set list until the end of today.</p>
            <div class="setlist-end-actions">
                <button type="button" class="btn btn-danger setlist-end-btn" data-service-confirm>End service</button>
                <button type="button" class="btn btn-outline-secondary setlist-end-btn" data-service-cancel>Keep going</button>
            </div>
        </div>`, 'alertdialog');
    el.querySelector('[data-service-cancel]').addEventListener('click', () => el.close());
    el.querySelector('[data-service-confirm]').addEventListener('click', () => { el.remove(); p.onConfirm(); });
    /* The safe choice has focus first, so an accidental Enter does not end the service. */
    el.querySelector('[data-service-cancel]').focus();
}

/**
 * The "End of song. Next: … press again" note (two-level controls, W2b).
 * A live-region status, shown above the bottom bar; it never takes focus and
 * ignores taps, so it cannot get in the way of the lyrics or the buttons.
 * It hides itself after `ms`, and is removed with every other piece.
 *
 * @param {{text:string, ms:number}} p
 */
export function showEdgePrompt(p) {
    hideEdgePrompt();
    const el = document.createElement('div');
    el.id = 'service-edge-prompt';
    el.className = 'service-edge-prompt';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.textContent = p.text;
    document.body.appendChild(el);
    edgePromptTimer = setTimeout(hideEdgePrompt, p.ms);
}

/** Hide the "press again" note now. */
export function hideEdgePrompt() {
    clearTimeout(edgePromptTimer);
    edgePromptTimer = null;
    document.getElementById('service-edge-prompt')?.remove();
}

/**
 * A cue card (#2305, D-037/D-038, plan phase W4): the screen for a step that
 * is not a song (Prayer, Sermon, Offering…). The step name is large; below it
 * are big Previous / Next buttons that say where they lead, a List button and
 * "Show on screen" (the projector shows the step name, D-038 item 5).
 *
 * A full-screen layer on <body>, so — rule #32 — it is torn down first on every
 * navigation with every other service piece. It is the screen the person is
 * ON, so Escape does not close it (that would leave them on a page that is not
 * their place); the buttons move them on.
 *
 * @param {{title:string, noun:string, position:number, total:number, index:number,
 *          prevTitle:?string, nextTitle:?string,
 *          onPrev:Function, onNext:Function, onList:Function, onShow:Function, onEnd:Function}} p
 * @returns {HTMLElement}
 */
export function renderCueCard(p) {
    document.getElementById('service-cue-card')?.remove();
    const el = document.createElement('div');
    el.id = 'service-cue-card';
    el.className = 'service-cue';
    el.dataset.cueIndex = String(p.index);
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', 'service-cue-title');
    const side = (dir, title, handler) => (handler && title !== null
        ? `<button type="button" class="btn btn-primary service-cue-btn" data-cue-${dir}>
               <span class="service-cue-btn-dir">${dir === 'prev' ? 'Previous' : 'Next'}</span>
               <span class="service-cue-btn-title">${escapeHtml(title)}</span>
           </button>`
        : `<button type="button" class="btn btn-outline-secondary service-cue-btn" disabled>
               <span class="service-cue-btn-dir">${dir === 'prev' ? 'Previous' : 'Next'}</span>
               <span class="service-cue-btn-title">${dir === 'prev' ? 'Start of the service' : 'End of the service'}</span>
           </button>`);
    el.innerHTML = `
        <div class="service-cue-top">
            <span class="service-cue-count">${escapeHtml(p.noun)} ${p.position} of ${p.total}</span>
            <button type="button" class="btn btn-sm btn-outline-danger service-strip-btn" data-cue-end>End service</button>
        </div>
        <div class="service-cue-body">
            <h2 id="service-cue-title" class="service-cue-title">${escapeHtml(p.title)}</h2>
        </div>
        <div class="service-cue-actions">
            <button type="button" class="btn btn-outline-secondary service-cue-small" data-cue-list>
                <i class="fa-solid fa-list-ol me-1" aria-hidden="true"></i>List</button>
            <button type="button" class="btn btn-outline-secondary service-cue-small" data-cue-show>
                <i class="fa-solid fa-display me-1" aria-hidden="true"></i>Show on screen</button>
        </div>
        <div class="service-cue-nav">
            ${side('prev', p.prevTitle, p.onPrev)}
            ${side('next', p.nextTitle, p.onNext)}
        </div>`;
    el.querySelector('[data-cue-prev]')?.addEventListener('click', () => p.onPrev());
    el.querySelector('[data-cue-next]')?.addEventListener('click', () => p.onNext());
    el.querySelector('[data-cue-list]').addEventListener('click', () => p.onList());
    el.querySelector('[data-cue-show]').addEventListener('click', () => p.onShow());
    el.querySelector('[data-cue-end]').addEventListener('click', () => p.onEnd());
    /* Focus stays inside; Escape is deliberately not handled (see above). */
    el.addEventListener('keydown', (e) => {
        if (e.key !== 'Tab') return;
        const btns = [...el.querySelectorAll('button:not([disabled])')];
        if (!btns.length) return;
        const first = btns[0], last = btns[btns.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    document.body.appendChild(el);
    (el.querySelector('[data-cue-next]') || el.querySelector('[data-cue-list]')).focus();
    return el;
}

/**
 * "Ready for Worship" (#2305 plan W7): which songs are saved on this device,
 * and one button to save the missing ones. Returns `{ el, update }`; call
 * `update(state)` as the answer changes. The answer is words as well as icons
 * ("Saved" / "Not saved"), never colour alone, and the headline is a live
 * region so a screen reader hears the result.
 *
 * @param {{name:string, onSave:Function, onClose?:Function}} p
 * @returns {{el:HTMLElement, update:(s:{headline:string, rows:Array<{id:string,title:?string,saved:boolean}>,
 *            missing:number, busy:boolean, note?:string}) => void}}
 */
export function openReadyDialog(p) {
    const el = openDialog('service-ready-dialog', 'service-ready-title', `
        <div class="setlist-end-card service-list-card">
            <h2 id="service-ready-title" class="h4">Ready for Worship</h2>
            <p class="text-body-secondary small mb-2">${escapeHtml(p.name || '')}</p>
            <p class="service-ready-headline fw-semibold" role="status" aria-live="polite" data-ready-headline>Checking\u2026</p>
            <ul class="service-list service-ready-list" data-ready-rows aria-label="Songs and whether they are saved"></ul>
            <p class="small text-body-secondary" data-ready-note></p>
            <div class="setlist-end-actions">
                <button type="button" class="btn btn-primary setlist-end-btn" data-ready-save hidden>Save the missing songs</button>
                <button type="button" class="btn btn-outline-secondary setlist-end-btn" data-ready-close>Close</button>
            </div>
        </div>`, 'dialog');
    const saveBtn = el.querySelector('[data-ready-save]');
    el.querySelector('[data-ready-close]').addEventListener('click', () => { el.close(); p.onClose?.(); });
    saveBtn.addEventListener('click', () => p.onSave());
    el.querySelector('[data-ready-close]').focus();
    return {
        el,
        update(s) {
            el.querySelector('[data-ready-headline]').textContent = s.headline;
            el.querySelector('[data-ready-rows]').innerHTML = s.rows.map((r) => `
                <li class="service-ready-row${r.saved ? ' is-saved' : ' is-missing'}">
                    <span class="service-ready-mark" aria-hidden="true">${r.saved ? '\u2713' : '\u2717'}</span>
                    <span class="service-ready-title">${escapeHtml(r.title || r.id)}</span>
                    <span class="service-ready-state">${r.saved ? 'Saved' : 'Not saved'}</span>
                </li>`).join('');
            el.querySelector('[data-ready-note]').textContent = s.note || '';
            saveBtn.hidden = !(s.missing > 0);
            saveBtn.disabled = !!s.busy;
            saveBtn.textContent = s.busy ? 'Saving\u2026' : 'Save the missing songs';
        },
    };
}

/**
 * The leader's private note for one song (#2305 W8). A small dialog with a
 * text box; Save keeps it, Cancel (or Escape) leaves the saved note as it was.
 * An empty box clears the note. The text is only ever put in the box as TEXT
 * (never markup).
 *
 * @param {{title:string, text:string, onSave:(text:string)=>void}} p
 * @returns {HTMLElement}
 */
export function openNotesDialog(p) {
    const el = openDialog('service-notes-dialog', 'service-notes-title', `
        <div class="setlist-end-card service-list-card">
            <h2 id="service-notes-title" class="h4">${escapeHtml(p.title || 'Song')}: your note</h2>
            <label for="service-notes-text" class="form-label small text-body-secondary">
                Only you can see this. It is not shown to people following along, in share links, or to anyone else who edits the list.
            </label>
            <textarea id="service-notes-text" class="form-control service-notes-text" rows="6" maxlength="${LEADER_NOTE_MAX}"></textarea>
            <p class="small text-body-secondary mt-1 mb-3" data-notes-count aria-live="off"></p>
            <div class="setlist-end-actions">
                <button type="button" class="btn btn-primary setlist-end-btn" data-notes-save>Save note</button>
                <button type="button" class="btn btn-outline-secondary setlist-end-btn" data-notes-cancel>Cancel</button>
            </div>
        </div>`, 'dialog');
    const box = el.querySelector('#service-notes-text');
    box.value = typeof p.text === 'string' ? p.text : '';
    const count = el.querySelector('[data-notes-count]');
    const showCount = () => { count.textContent = `${Array.from(box.value).length} of ${LEADER_NOTE_MAX} characters`; };
    showCount();
    box.addEventListener('input', showCount);
    el.querySelector('[data-notes-cancel]').addEventListener('click', () => el.close());
    el.querySelector('[data-notes-save]').addEventListener('click', () => { const text = cleanLeaderNote(box.value); el.remove(); p.onSave(text); });
    box.focus();
    return el;
}
