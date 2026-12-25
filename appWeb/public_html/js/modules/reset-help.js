/**
 * reset-help.js - "may your church help you back in?" (the one-time question, and its Settings list)
 * ============================================================================
 * #2300 phase W3 (helping a person with no email back in); decision D-042.
 *
 * ELI5
 * ----
 * A person who has no email address cannot get a "forgot password" email. Their church's administrators can
 * make them a one-use link, but ONLY if the person said yes first, while signed in. This file asks that
 * question once (never while something else is going on) and shows the answers in Settings > Security, where
 * the person can change them at any time or cancel a link somebody made for them.
 *
 * Detailed
 * --------
 *  - Rules for what to ask live in `pickChurchToAsk()` (pure, tested): only a signed-in person with no email;
 *    only a church that has an active administrator; only a church not asked about before; never a church the
 *    person already said yes to.
 *  - "Asked" is remembered per church id in `ihymns_reset_help_asked` (registry entry privacy.resetHelpAsked),
 *    BEFORE the question is shown, so closing it, saying no, or reloading never asks again. A church that
 *    appears later asks once about itself.
 *  - Closing the question is "no": the focus starts on No, Escape and the backdrop mean No. Nothing is sent
 *    to the server for a no (no answer and "no" are the same: the person asks the iHymns team).
 *  - It never appears during a service (Service Mode), while presenting, or on top of another dialog; it tries
 *    again a little later (a few times only).
 *  - Every call is a POST of the one API action `account_reset_help`; the server decides who may answer for
 *    whom (only the signed-in person, only for their own membership). Messages are chosen from the HTTP
 *    status and the `reason` word, never the server's sentence (rule #35).
 *  - Text from the server (church names, administrators' names) is only ever set with `textContent`.
 *
 * @module modules/reset-help
 */

import { apiFetch } from '../utils/api-client.js';
import { chooseDialog } from '../utils/confirm-dialog.js';
import { STORAGE_RESET_HELP_ASKED, STORAGE_SERVICE_MODE, EVT_AUTH_CHANGED } from '../constants.js';

/** Session keys that mean "this person is in the middle of a live service" (kept equal to service-follow.js and live-follow.js). */
export const SESSION_LIVE_KEYS = Object.freeze(['ihymns_sf_presence', 'ihymns_lf_host', 'ihymns_lf_follow']);

/** The two API actions this file talks to. A guard checks they exist in api.php. */
export const RESET_HELP_ACTION = 'account_reset_help';
export const RESET_LINK_CANCEL_ACTION = 'account_reset_link_cancel';

/** The server reason words this file knows (kept equal to includes/password_reset_admin.php by a guard). */
export const RESET_HELP_REASONS = Object.freeze({
    OK: 'ok', NOT_MEMBER: 'not_a_member', NOT_READY: 'not_ready', TRY_AGAIN: 'try_again', BAD_REQUEST: 'bad_request',
});

/** How many times the question retries when something else is on screen, and how long it waits between tries. */
export const ASK_RETRY_LIMIT = 3;
export const ASK_RETRY_MS = 60_000;
const ASK_FIRST_DELAY_MS = 4_000;

/** The church ids already asked about. Anything that is not a list of whole numbers is "none". @returns {number[]} */
export function readAsked(storage) {
    try {
        const v = JSON.parse(storage.getItem(STORAGE_RESET_HELP_ASKED));
        return Array.isArray(v) ? v.filter((n) => Number.isInteger(n) && n > 0) : [];
    } catch (_e) { return []; }
}

/** Remember that this church has been asked about. @returns {boolean} true when it was written */
export function markAsked(storage, orgId) {
    const list = readAsked(storage);
    if (!list.includes(orgId)) list.push(orgId);
    try { storage.setItem(STORAGE_RESET_HELP_ASKED, JSON.stringify(list.slice(-50))); return true; } catch (_e) { return false; }
}

/**
 * Which church (if any) should be asked about now?
 *
 * @param {{churches?: Array<{org_id:number,name:string,admins:string[],allowed:boolean}>, hasEmail?: boolean, asked?: number[]}} s
 * @returns {{org_id:number,name:string,admins:string[],allowed:boolean}|null}
 */
export function pickChurchToAsk(s) {
    if (!s || s.hasEmail !== false) return null;          // unknown or true: never ask
    const asked = Array.isArray(s.asked) ? s.asked : [];
    for (const c of (Array.isArray(s.churches) ? s.churches : [])) {
        if (!c || !Number.isInteger(c.org_id)) continue;
        if (c.allowed === true) continue;                  // already said yes
        if (!Array.isArray(c.admins) || c.admins.length === 0) continue;   // nobody there to help
        if (asked.includes(c.org_id)) continue;
        return c;
    }
    return null;
}

/** "Ruth A.", "Ruth A. and Tom B.", "Ruth A., Tom B. and Sam C." */
export function joinNames(names) {
    const n = (names || []).map(String).filter(Boolean);
    if (n.length <= 1) return n.join('');
    return n.slice(0, -1).join(', ') + ' and ' + n[n.length - 1];
}

/** The words of the question. */
export function questionWords(church) {
    const who = joinNames(church.admins);
    return {
        title: `May ${church.name} help you back in?`,
        body: `If you forget your password, may ${church.name} help you back in? Its administrators are ${who}. `
            + 'They would be able to open your account, so only say yes if you know them. '
            + 'Or add an email address to your account instead.',
        yes: 'Yes, they may help me',
        no: 'No',
    };
}

/** Is it a calm moment? Not in a service, not following or hosting a live session, not presenting, not on top of another dialog. */
export function isQuietNow(doc, storage, session) {
    try {
        if (doc.querySelector('.modal.show, .presentation-overlay, [aria-modal="true"]')) return false;
        const sm = storage.getItem(STORAGE_SERVICE_MODE);
        if (sm !== null && sm !== '' && sm !== 'null' && sm !== '{}') return false;
    } catch (_e) { /* unreadable: treat as quiet */ }
    try {
        const ss = session || doc.defaultView?.sessionStorage;
        if (ss) {
            for (const key of SESSION_LIVE_KEYS) {
                const v = ss.getItem(key);
                if (v !== null && v !== '' && v !== 'null' && v !== '{}') return false;
            }
        }
    } catch (_e) { /* unreadable: treat as quiet */ }
    return true;
}

/** POST to one action. Never throws. @returns {Promise<{ok:boolean,status:number,reason:?string,data:?object}>} */
export async function postResetHelp(app, action, body = {}) {
    try {
        const res = await apiFetch(`${app.config.apiUrl}?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(app.userAuth?.authHeaders?.() || {}) },
            body: JSON.stringify(body),
        });
        let data = null;
        try { data = await res.json(); } catch (_e) { /* no body */ }
        return { ok: res.ok, status: res.status, reason: (data && typeof data.reason === 'string') ? data.reason : null, data };
    } catch (_e) {
        return { ok: false, status: 0, reason: null, data: null };    // offline
    }
}

/**
 * Ask the one-time question if it is due. Safe to call often.
 *
 * @param {{app: object, doc?: Document, storage?: Storage, post?: Function, ask?: Function, attempt?: number}} o
 * @returns {Promise<'not_signed_in'|'busy'|'unavailable'|'nothing_to_ask'|'yes'|'no'|'could_not_save'>}
 */
export async function maybeAskResetHelp(o) {
    const app = o.app;
    const doc = o.doc || document;
    const storage = o.storage || localStorage;
    const post = o.post || ((action, body) => postResetHelp(app, action, body));
    const ask = o.ask || chooseDialog;
    const session = o.session;
    if (!app?.userAuth?.isLoggedIn?.()) return 'not_signed_in';
    /* Without the page's dialog library the only way to ask is the browser's own box: do not ask, and do not mark it as asked. */
    if (!o.ask && !(doc.defaultView?.bootstrap?.Modal)) return 'unavailable';
    if (!isQuietNow(doc, storage, session)) {
        const attempt = (o.attempt || 0) + 1;
        if (attempt <= ASK_RETRY_LIMIT) setTimeout(() => { maybeAskResetHelp({ ...o, attempt }); }, ASK_RETRY_MS);
        return 'busy';
    }
    const r = await post(RESET_HELP_ACTION, {});
    if (!r.ok || !r.data) return 'unavailable';
    const church = pickChurchToAsk({ churches: r.data.churches, hasEmail: r.data.has_email, asked: readAsked(storage) });
    if (!church) return 'nothing_to_ask';

    /* The request took a moment: check again that nothing else has started, right before showing it. */
    if (!isQuietNow(doc, storage, session)) {
        const attempt = (o.attempt || 0) + 1;
        if (attempt <= ASK_RETRY_LIMIT) setTimeout(() => { maybeAskResetHelp({ ...o, attempt }); }, ASK_RETRY_MS);
        return 'busy';
    }

    /* Remembered BEFORE it is shown: closing, saying no, or reloading must never ask again. */
    if (markAsked(storage, church.org_id)) app.syncStorage?.(STORAGE_RESET_HELP_ASKED);
    const w = questionWords(church);
    const id = await ask({
        title: w.title, body: w.body,
        choices: [{ id: 'yes', label: w.yes, primary: true }, { id: 'no', label: w.no }],
    });
    if (id !== 'yes') return 'no';
    const saved = await post(RESET_HELP_ACTION, { org_id: church.org_id, allowed: true });
    if (!saved.ok) {
        app.showToast?.('That could not be saved just now. You can answer in Settings > Security.', 'warning', 6000);
        return 'could_not_save';
    }
    app.showToast?.(`${church.name} may now help you back in. You can change this in Settings > Security.`, 'success', 5000);
    return 'yes';
}

/** Ask once a little after sign-in or page load, and again whenever the signed-in person changes. Safe to call twice. */
export function installResetHelpQuestion(app, doc = document, storage = localStorage) {
    if (!app || app.__resetHelpInstalled) return;
    app.__resetHelpInstalled = true;
    const later = () => setTimeout(() => { maybeAskResetHelp({ app, doc, storage }); }, ASK_FIRST_DELAY_MS);
    later();
    doc.addEventListener(EVT_AUTH_CHANGED, later);
}

/* ------------------------------------------------------------------ Settings > Security ---- */

/** Draw the list of churches with a yes/no switch each. Every piece of text is set with textContent. */
export function renderChurchList(doc, container, churches, onChange) {
    container.textContent = '';
    for (const c of churches) {
        const row = doc.createElement('div');
        row.className = 'form-check form-switch mb-3';
        const input = doc.createElement('input');
        input.type = 'checkbox';
        input.className = 'form-check-input';
        input.role = 'switch';
        input.id = `reset-help-church-${c.org_id}`;
        input.checked = c.allowed === true;
        input.dataset.orgId = String(c.org_id);
        const label = doc.createElement('label');
        label.className = 'form-check-label';
        label.htmlFor = input.id;
        const strong = doc.createElement('strong');
        strong.textContent = `${c.name} may help me back in`;
        const small = doc.createElement('small');
        small.className = 'form-text text-muted d-block';
        small.textContent = c.admins.length
            ? `Its administrators: ${joinNames(c.admins)}. They could open your account if you forget your password, so only say yes if you know them.`
            : 'This church has no active administrator at the moment.';
        label.append(strong, small);
        row.append(input, label);
        container.appendChild(row);
        input.addEventListener('change', () => { onChange(c, input); });
    }
}

/**
 * Wire the Settings > Security card. Safe to call every time the page is drawn.
 *
 * @param {Document} doc
 * @param {object} app  needs userAuth.isLoggedIn(), config.apiUrl, optionally showToast and syncStorage
 * @param {Storage} storage
 * @param {{post?: Function}} [deps] test hook
 */
export async function bindResetHelpSettings(doc, app, storage, deps = {}) {
    const card = doc.getElementById('reset-help-card');
    if (!card) return;
    const list = doc.getElementById('reset-help-list');
    const note = doc.getElementById('reset-help-note');
    const cancelRow = doc.getElementById('reset-help-cancel-row');
    const cancelBtn = doc.getElementById('reset-help-cancel-btn');
    const post = deps.post || ((action, body) => postResetHelp(app, action, body));
    const toast = (m, t, ms) => { try { app.showToast?.(m, t, ms); } catch (_e) { /* no toast */ } };

    const loggedIn = !!app?.userAuth?.isLoggedIn?.();
    card.classList.toggle('d-none', !loggedIn);
    if (!loggedIn) return;

    const load = async () => {
        const r = await post(RESET_HELP_ACTION, {});
        if (!r.ok || !r.data) {
            note.textContent = 'This could not be loaded just now. Please try again in a moment.';
            list.textContent = '';
            return;
        }
        const hasEmail = r.data.has_email === true;
        const churches = Array.isArray(r.data.churches) ? r.data.churches : [];
        cancelRow.classList.toggle('d-none', hasEmail);
        if (hasEmail) {
            note.textContent = 'Your account has an email address, so "Forgot password" sends a link there. Church help is only for accounts with no email address.';
            list.textContent = '';
            return;
        }
        note.textContent = churches.length
            ? 'Your account has no email address. If you forget your password, a church you choose below can make you a one-use link. Nobody can do this unless you say yes here.'
            : 'Your account has no email address. If you forget your password, ask the iHymns team. (Add an email address to your account to use "Forgot password".)';
        renderChurchList(doc, list, churches, async (church, input) => {
            const want = input.checked;
            const saved = await post(RESET_HELP_ACTION, { org_id: church.org_id, allowed: want });
            if (!saved.ok) {
                input.checked = !want;                       // put the switch back to what is really stored
                toast('That could not be saved just now, so it was left as it was.', 'warning', 5000);
                return;
            }
            if (markAsked(storage, church.org_id)) app.syncStorage?.(STORAGE_RESET_HELP_ASKED);
            toast(want ? `${church.name} may now help you back in.` : `${church.name} can no longer help you back in. Any waiting link was cancelled.`, 'info', 4000);
        });
    };
    await load();

    if (cancelBtn && !cancelBtn.dataset.bound) {
        cancelBtn.dataset.bound = '1';
        cancelBtn.addEventListener('click', async () => {
            const r = await post(RESET_LINK_CANCEL_ACTION, {});
            toast(r.ok
                ? ((r.data && r.data.cancelled > 0) ? 'The waiting link was cancelled.' : 'There was no waiting link.')
                : 'That could not be done just now. Please try again.', r.ok ? 'info' : 'warning', 4000);
        });
    }
}
