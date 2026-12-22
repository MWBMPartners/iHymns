/**
 * iHymns — What a person FOLLOWING a service sees (#2305, D-037, D-038, plan phase W6)
 *
 * ELI5: when the leader runs a set list as a service, followers get a thin strip
 * across the top ("Song 3 of 7 · Next: Amazing Grace"). If the next song's title
 * may not be shown to them it just says "Next: song 4 of 7". On a step that is
 * not a song (Prayer) the whole screen shows the step name, large, with
 * "Step 4 of 7". An "Order" button opens a list of where we are, unless the
 * leader switched "Show the order" off.
 *
 * Detail:
 *   - Both follower clients (service-follow.js and live-follow.js) call
 *     showFollowerRun(run) with whatever the server sent (or null), so the two
 *     can never disagree. The words come from the pure followerRunView() in
 *     service-run.js.
 *   - Every piece is `position: fixed` on <body>, so (rule #32) showFollowerRun()
 *     removes every piece FIRST, before any early return, and
 *     removeFollowerRun() is called when following stops.
 *   - A real ES module (rule #30); no network request here (rule #31).
 *   - A change of place is announced once, politely, through the shared announcer.
 *     The cue layer sits under the follow banner (z-index 1040 vs 1080) so
 *     "Leave" is always reachable. The Order sheet traps focus, closes on
 *     Escape and gives focus back to its button.
 *
 * Guards: tests/test-service-follow-run.js
 */
import { escapeHtml } from '../utils/html.js';
import { announce } from '../utils/announce.js';
import { followerRunView, followerOrderRows } from './service-run.js';

/** Every element id this file puts on <body>. */
export const FOLLOWER_RUN_IDS = ['service-follow-run', 'service-follow-cue', 'service-follow-order'];

/** Last place announced, so a repeat of the same state is silent. */
let lastKey = '';
/** A step that is not a song has been seen in this service (keeps "Step" stable). */
let sawCue = false;

/** Remove every piece and forget the last place. */
export function removeFollowerRun() {
    for (const id of FOLLOWER_RUN_IDS) document.getElementById(id)?.remove();
    document.body.classList.remove('has-service-strip');
    lastKey = '';
    sawCue = false;
}

/** Open the order sheet for the current view. */
function openOrder(view, opener) {
    document.getElementById('service-follow-order')?.remove();
    const rows = followerOrderRows(view).map((r) => `
        <li class="service-follow-order-row is-${r.state}"${r.state === 'now' ? ' aria-current="true"' : ''}>
            <span class="service-list-num">${r.n}</span>
            <span class="service-list-title">${escapeHtml(r.text)}</span>
            <span class="visually-hidden">${r.state === 'done' ? ' (done)' : r.state === 'now' ? ' (now)' : r.state === 'next' ? ' (next)' : ''}</span>
        </li>`).join('');
    const el = document.createElement('div');
    el.id = 'service-follow-order';
    el.className = 'setlist-end-screen service-dialog';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', 'service-follow-order-title');
    el.innerHTML = `
        <div class="setlist-end-card service-list-card">
            <h2 id="service-follow-order-title" class="h4">Where we are</h2>
            <ol class="service-list" aria-label="Order of the service">${rows}</ol>
            <div class="setlist-end-actions">
                <button type="button" class="btn btn-outline-secondary setlist-end-btn" data-follow-close>Close</button>
            </div>
        </div>`;
    const close = () => {
        el.remove();
        if (opener && document.contains(opener) && typeof opener.focus === 'function') opener.focus();
    };
    el.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
        if (e.key !== 'Tab') return;
        const btns = [...el.querySelectorAll('button')];
        const first = btns[0], last = btns[btns.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    el.querySelector('[data-follow-close]').addEventListener('click', close);
    document.body.appendChild(el);
    el.querySelector('[data-follow-close]').focus();
}

/**
 * Draw what a follower sees for the leader's `run` block, or nothing when
 * there is none (an older leader, or a set list that is not a service).
 *
 * @param {?object} run  The `run` block exactly as the server sent it
 * @returns {boolean} true when something was drawn
 */
export function showFollowerRun(run) {
    /* Rule #32: tear down first, before any early return. */
    const hadOrderOpen = !!document.getElementById('service-follow-order');
    for (const id of FOLLOWER_RUN_IDS) document.getElementById(id)?.remove();
    document.body.classList.remove('has-service-strip');

    if (run && run.current && run.current.kind === 'cue') sawCue = true;
    const view = followerRunView(run, sawCue);
    if (!view) { lastKey = ''; return false; }

    const orderBtn = view.showOrder
        ? '<button type="button" class="btn btn-sm btn-outline-secondary service-strip-btn" data-follow-order>Order</button>'
        : '';

    const strip = document.createElement('div');
    strip.id = 'service-follow-run';
    strip.className = 'service-strip';
    /* A plain region: a change is said once through announce(), not twice by a live region too. */
    strip.setAttribute('role', 'region');
    strip.setAttribute('aria-label', 'Service');
    strip.innerHTML = `
        <span class="service-strip-text">${escapeHtml(view.countText)} &middot; ${escapeHtml(view.nextText)}</span>
        ${orderBtn}`;
    document.body.appendChild(strip);
    document.body.classList.add('has-service-strip');

    if (view.isCue) {
        const cue = document.createElement('div');
        cue.id = 'service-follow-cue';
        cue.className = 'service-cue';
        cue.setAttribute('role', 'region');
        cue.setAttribute('aria-labelledby', 'service-follow-cue-title');
        cue.innerHTML = `
            <div class="service-cue-top">
                <span class="service-cue-count">${escapeHtml(view.countText)}</span>
                ${orderBtn.replace('data-follow-order', 'data-follow-order-cue')}
            </div>
            <div class="service-cue-body">
                <h2 id="service-follow-cue-title" class="service-cue-title">${escapeHtml(view.title)}</h2>
            </div>
            <p class="service-follow-cue-next">${escapeHtml(view.nextText)}</p>`;
        document.body.appendChild(cue);
    }

    document.querySelectorAll('[data-follow-order], [data-follow-order-cue]').forEach((b) => {
        b.addEventListener('click', () => openOrder(view, b));
    });
    /* A refresh while the sheet was open keeps it open (its button is new). */
    if (hadOrderOpen && view.showOrder) openOrder(view, document.querySelector('[data-follow-order], [data-follow-order-cue]'));

    const key = `${view.position}/${view.total}/${view.isCue ? view.title : 's'}`;
    if (key !== lastKey) {
        lastKey = key;
        announce(view.isCue ? `${view.countText}: ${view.title}. ${view.nextText}.` : `${view.countText}. ${view.nextText}.`);
    }
    return true;
}
