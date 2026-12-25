/**
 * reset-help-admin.js - the "Help them sign in" button for church administrators and site administrators
 * ============================================================================
 * #2300 phase W3 (helping a person with no email back in); decision D-042.
 *
 * ELI5
 * ----
 * A button next to a person's name opens a small window. The administrator proves it is really them (their own
 * password, or a code sent to their own email), and the server makes ONE link that works once, for one hour.
 * The link is shown once, with a Copy button. The administrator gives it to the person in person or in a message
 * only that person can read. Nothing here ever shows or stores the link anywhere else.
 *
 * Detailed
 * --------
 *  - Two kinds of button: `data-reset-help-admin="church"` (needs data-org-id and data-user-id; API action
 *    org_admin_member_reset_link) and `="site"` (needs data-user-id; API action admin_user_reset_link). The server
 *    decides who may use each; the button is only a way to ask.
 *  - Messages come from the HTTP status plus the `reason` word (rule #35), never the server's sentence. The same
 *    words are used whatever the reason behind a refusal, so the window never says more than the person needs.
 *  - The Help button is disabled while a request is waiting, so a double click cannot make two links.
 *  - The link is put in the page with `value`/`textContent` only, kept out of the address bar, logs and storage,
 *    and wiped (field emptied) when the window closes.
 *  - The administrator's own identity check reuses the emailed-code request from account-data.js.
 *
 * @module modules/reset-help-admin
 */

import { apiFetch } from '../utils/api-client.js';
import { requestEmailCode } from './account-data.js';

export const ACTION_CHURCH = 'org_admin_member_reset_link';
export const ACTION_SITE = 'admin_user_reset_link';

/** The words shown for each outcome. Chosen from status + reason only. */
export function outcomeWords(status, reason) {
    if (status === 200) return { kind: 'success', text: 'Here is the link. It works once, for one hour. Give it to them in person or in a message only they can read.' };
    if (status === 401) return { kind: 'danger', text: 'That did not check out. Please try again.' };
    if (status === 409 && reason === 'has_email') return { kind: 'warning', text: 'This person has an email address, so they can use "Forgot password" to get back in.' };
    if (status === 409 && reason === 'not_ready') return { kind: 'warning', text: 'This is not set up on this site yet. Please ask a site administrator.' };
    if (status === 409)   /* not_eligible: one answer for every reason about the person, so nothing extra is learnt */ return { kind: 'warning', text: 'This person cannot be helped from here. Ask them to contact the iHymns team.' };
    if (status === 429) return { kind: 'warning', text: 'This has been tried too many times for now. Please wait a while and try again.' };
    if (status === 503) return { kind: 'warning', text: 'This is not available just now. Please try again later.' };
    if (status === 403) return { kind: 'danger', text: 'You are not able to do this.' };
    if (status === 400) return { kind: 'danger', text: 'Something was missing. Please close this window and try again.' };
    return { kind: 'danger', text: 'That could not be done just now. Please try again.' };
}

/** Which API action a button asks for. Unknown kinds ask for nothing. */
export function actionFor(kind) {
    return kind === 'church' ? ACTION_CHURCH : kind === 'site' ? ACTION_SITE : '';
}

/** The request body. The proof is the password, or else the emailed code; never both. */
export function buildBody({ kind, orgId, userId, password, emailCode }) {
    const body = { user_id: userId };
    if (kind === 'church') body.org_id = orgId;
    if (password) body.password = password;
    else if (emailCode) body.email_code = emailCode;
    return body;
}

/** Ask the server. Never throws. @returns {Promise<{status:number, reason:?string, link:?string}>} */
export async function requestLink(kind, body, request = apiFetch) {
    const action = actionFor(kind);
    if (!action) return { status: 0, reason: 'bad_request', link: null };
    try {
        const res = await request(`/api?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
            body: JSON.stringify(body),
        });
        let data = null;
        try { data = await res.json(); } catch (_e) { /* no body */ }
        const link = (res.status === 200 && data && typeof data.link === 'string') ? data.link : null;
        return { status: res.status, reason: (data && typeof data.reason === 'string') ? data.reason : null, link };
    } catch (_e) {
        return { status: 0, reason: null, link: null };
    }
}

/** Wire every button on the page and the one shared window. Safe to call twice. */
export function bindAdminResetHelp(doc = document, deps = {}) {
    const modalEl = doc.getElementById('reset-help-admin-modal');
    if (!modalEl || modalEl.dataset.bound === '1') return;
    modalEl.dataset.bound = '1';
    const $ = (id) => doc.getElementById(id);
    const who = $('reset-help-admin-who');
    const pw = $('reset-help-admin-password');
    const myEmail = $('reset-help-admin-email');
    const sendCode = $('reset-help-admin-send-code');
    const code = $('reset-help-admin-code');
    const go = $('reset-help-admin-go');
    const msg = $('reset-help-admin-msg');
    const resultRow = $('reset-help-admin-result');
    const linkBox = $('reset-help-admin-link');
    const copy = $('reset-help-admin-copy');
    const formRow = $('reset-help-admin-form');
    const send = deps.requestLink || requestLink;
    const emailCodeRequest = deps.requestEmailCode || requestEmailCode;
    let current = null;

    const say = (text, kind) => { msg.textContent = text; msg.className = 'alert py-2 small mb-2 alert-' + kind; msg.classList.remove('d-none'); };
    const wipe = () => { linkBox.value = ''; pw.value = ''; code.value = ''; resultRow.classList.add('d-none'); formRow.classList.remove('d-none'); msg.classList.add('d-none'); go.disabled = false; go.removeAttribute('aria-busy'); };

    doc.addEventListener('click', (ev) => {
        const btn = ev.target instanceof Element ? ev.target.closest('[data-reset-help-admin]') : null;
        if (!btn) return;
        const kind = btn.getAttribute('data-reset-help-admin');
        const userId = parseInt(btn.getAttribute('data-user-id') || '', 10);
        const orgId = parseInt(btn.getAttribute('data-org-id') || '', 10);
        if (!actionFor(kind) || !(userId > 0) || (kind === 'church' && !(orgId > 0))) return;
        current = { kind, userId, orgId, name: btn.getAttribute('data-username') || '' };
        wipe();
        who.textContent = current.name;
        const M = (deps.window || window).bootstrap?.Modal;
        if (M) M.getOrCreateInstance(modalEl).show();
        pw.focus();
    });

    modalEl.addEventListener('hidden.bs.modal', () => { wipe(); current = null; });

    sendCode.addEventListener('click', async () => {
        sendCode.disabled = true;
        const r = await emailCodeRequest(myEmail.value || '');
        say(r.message, r.ok ? 'info' : 'danger');
        sendCode.disabled = false;
        if (r.ok) code.focus();
    });

    go.addEventListener('click', async () => {
        if (!current || go.disabled) return;
        if (!pw.value && !code.value.trim()) {   /* nothing to prove with: ask, do not send */
            say('Please enter your password, or the code sent to your email.', 'warning');
            return;
        }
        const asked = current;               /* the person this request is for */
        go.disabled = true;
        go.setAttribute('aria-busy', 'true');
        try {
            const r = await send(asked.kind, buildBody({ kind: asked.kind, orgId: asked.orgId, userId: asked.userId, password: pw.value, emailCode: code.value.trim() }));
            if (current !== asked) return;   /* the window was closed or opened for someone else: show nothing */
            const w = outcomeWords(r.status, r.reason);
            say(w.text, w.kind);
            pw.value = ''; code.value = '';
            if (r.status === 200 && r.link) {
                linkBox.value = r.link;
                formRow.classList.add('d-none');
                resultRow.classList.remove('d-none');
                linkBox.focus(); linkBox.select();
                return;                      /* the button stays off: one request, one link */
            }
            go.disabled = (r.status === 429);
        } finally {
            if (current === asked) go.removeAttribute('aria-busy');
        }
    });

    copy.addEventListener('click', async () => {
        try { await (deps.clipboard || navigator.clipboard).writeText(linkBox.value); say('Copied. It works once, for one hour.', 'success'); }
        catch (_e) { linkBox.focus(); linkBox.select(); say('Select the link and copy it.', 'info'); }
    });
}
