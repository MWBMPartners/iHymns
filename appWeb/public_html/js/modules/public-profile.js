/**
 * iHymns - The optional public profile page (#2300, plan phase W12)
 * =================================================================
 *
 * ELI5
 * ----
 * Two small jobs, both for the public profile feature:
 *   1. On /profile/<handle> it puts the person's name in the browser tab title.
 *   2. On Settings it runs the "Public profile" card: switch the page on or off, pick the handle (the name
 *      in the address) and tick which of your shared set lists to show.
 *
 * Detailed
 * --------
 *  - A real ES module imported by router.js's afterPageLoad() (rule #30): the profile page and the Settings
 *    page are fragments that can never carry an inline script. Inputs are read from the DOM (`data-*`
 *    attributes and ids), never from a script block.
 *  - Requests use apiFetch() with `auth: true` (rule #31), which adds `X-Requested-With`, what the server's
 *    same-origin check (validateCsrfRequest, rule #29) looks for.
 *  - Failures are told apart by HTTP STATUS plus the machine `reason` word, never by the wording of the
 *    server's sentence (rule #35). The server is the only judge of a handle: this file holds no copy of the
 *    handle rules or the reserved-handle list (includes/public_profile.php is the one place).
 *  - The pure helpers are exported so tests/test-public-profile-ui.js can call them.
 *
 * @module modules/public-profile
 * @see includes/public_profile.php  the one core
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { EVT_AUTH_CHANGED, ACCOUNT_WRITES_OFF_REASON } from '../constants.js';

const ENDPOINT = '/api?action=public_profile';
const UPDATE_ENDPOINT = '/api?action=public_profile_update';
const REPORT_ENDPOINT = '/api?action=public_profile_report';

/**
 * PURE: the plain-English line for a refused save, chosen by status plus the machine reason word.
 *
 * @param {number} status
 * @param {string|null} reason
 * @returns {string}
 */
export function saveMessageFor(status, reason) {
    if (reason === ACCOUNT_WRITES_OFF_REASON) return 'Saving to accounts is paused on this site right now, so nothing was changed.';
    switch (reason) {
        case 'handle_too_short': return 'That handle is too short. Use at least 3 characters.';
        case 'handle_too_long': return 'That handle is too long. Use 30 characters or fewer.';
        case 'handle_invalid': return 'Use only letters, numbers, hyphens and underscores, starting and ending with a letter or number.';
        case 'handle_reserved': return 'That handle is not available. Please choose another.';
        case 'handle_taken': return 'That handle is already taken. Please choose another.';
        case 'handle_required': return 'Choose a handle before switching your page on.';
        case 'handle_is_username': return 'That handle is the same as your sign-in username. Tick the box below to use it anyway, or choose a different one.';
        case 'not_available': return 'Public profiles are not switched on for this site yet.';
        default: break;
    }
    if (status === 401) return 'You are no longer signed in. Sign in again and try once more.';
    if (status === 403) return 'That could not be done from this page. Reload the page and try again.';
    return 'Your profile could not be saved. Please try again.';
}

/**
 * PURE: the body to send, from what the card holds. A handle that is left empty is not sent.
 *
 * @param {{handle:string,isPublic:boolean,acceptUsername:boolean,shareIds:string[]}} f
 * @returns {object}
 */
export function buildUpdateBody(f) {
    const body = { isPublic: !!f.isPublic, shareIds: Array.isArray(f.shareIds) ? f.shareIds.slice() : [] };
    const handle = String(f.handle || '').trim();
    if (handle !== '') body.handle = handle;
    if (f.acceptUsername) body.acceptUsername = true;
    return body;
}

/** The address a person's page lives at, from a handle. */
export function profilePath(handle) {
    return '/profile/' + encodeURIComponent(String(handle || ''));
}

/**
 * PURE: the plain-English line for a refused report, chosen by status plus the machine reason word.
 *
 * @param {number} status
 * @param {string|null} reason
 * @returns {string}
 */
export function reportMessageFor(status, reason) {
    switch (reason) {
        case 'reason_invalid': return 'Please choose a reason.';
        case 'note_required': return 'Please say in the note what is wrong.';
        case 'note_too_long': return 'The note is too long. Please shorten it.';
        case 'email_invalid': return 'That email address does not look right. You can leave it empty.';
        case 'not_found': return 'This page is no longer available, so it could not be reported.';
        case 'too_many_for_page': return 'This page has been reported several times today already. An administrator will look at it.';
        case 'rate_limited': return 'Too many reports from this connection. Please wait a little and try again.';
        case 'not_available': return 'Reports are not switched on for this site yet.';
        default: break;
    }
    if (status === 429) return 'Too many reports from this connection. Please wait a little and try again.';
    if (status === 403) return 'That could not be sent from this page. Reload the page and try again.';
    return 'Your report could not be sent. Please try again.';
}

/**
 * PURE: the body to send from what the form holds. Empty optional fields are left out.
 *
 * @param {{handle:string,reason:string,note:string,replyEmail:string}} f
 * @returns {object}
 */
export function buildReportBody(f) {
    const body = { handle: String(f.handle || '').trim(), reason: String(f.reason || '').trim() };
    const note = String(f.note || '').trim();
    const email = String(f.replyEmail || '').trim();
    if (note !== '') body.note = note;
    if (email !== '') body.replyEmail = email;
    return body;
}

/* ---------- the profile page ---------- */

/** Hooks up the private "Report this page" form. Safe to call when the form is absent. */
function bootReportForm(page) {
    const form = page.querySelector('[data-profile-report-form]');
    if (!form || form.dataset.bound === '1') return;
    form.dataset.bound = '1';
    const handle = page.getAttribute('data-profile-handle') || '';
    const msg = form.querySelector('#profile-report-msg');
    const send = form.querySelector('#profile-report-send');
    const say = (text, kind) => {
        if (!msg) return;
        msg.textContent = text;
        msg.className = 'alert py-2 small mt-3 alert-' + kind;
        announce(text);
    };
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const body = buildReportBody({
            handle,
            reason: form.querySelector('#profile-report-reason')?.value,
            note: form.querySelector('#profile-report-note')?.value,
            replyEmail: form.querySelector('#profile-report-email')?.value,
        });
        if (body.reason === '') { say(reportMessageFor(400, 'reason_invalid'), 'warning'); return; }
        if (send) send.disabled = true;
        try {
            const res = await apiFetch(REPORT_ENDPOINT, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
                auth: true,
            });
            const data = await readJson(res);
            if (res.ok) {
                form.reset();
                say('Thank you. Your report has been sent privately to the site administrators.', 'success');
            } else {
                say(reportMessageFor(res.status, data && data.reason ? String(data.reason) : null), 'warning');
            }
        } catch (_e) {
            say(reportMessageFor(0, null), 'warning');
        } finally {
            if (send) send.disabled = false;
        }
    });
}

/** Entry point for /profile/<handle>: puts the person's name in the tab title. Safe to call on any page. */
export function bootPublicProfilePage() {
    const page = document.querySelector('[data-public-profile-page]');
    if (!page) return;
    bootReportForm(page);
    const name = (page.getAttribute('data-profile-name') || '').trim();
    if (name === '') return;
    const suffix = document.title.includes(' \u2014 ') ? document.title.split(' \u2014 ').pop() : 'iHymns';
    document.title = name + ' \u2014 ' + suffix;
}

/* ---------- the Settings card ---------- */

let boundCard = null;
let authListener = null;

function say(card, text, kind) {
    const el = card.querySelector('#public-profile-msg');
    if (!el) return;
    el.textContent = text;
    el.className = 'alert py-2 small alert-' + kind;
    announce(text);
}

function readJson(res) {
    return res.json().catch(() => null);
}

function drawState(card, state) {
    const on = card.querySelector('#public-profile-on');
    const handle = card.querySelector('#public-profile-handle');
    const url = card.querySelector('#public-profile-url');
    const hidden = card.querySelector('#public-profile-hidden');
    const list = card.querySelector('#public-profile-links');
    const none = card.querySelector('#public-profile-links-none');
    if (!state || state.available === false) {
        card.classList.add('d-none');
        return;
    }
    card.classList.remove('d-none');
    if (on) on.checked = !!state.isPublic;
    if (handle && typeof state.handle === 'string') handle.value = state.handle;
    if (url) {
        if (state.url && state.isPublic && !state.hidden) {
            url.textContent = location.origin + state.url;
            url.classList.remove('d-none');
        } else {
            url.textContent = '';
            url.classList.add('d-none');
        }
    }
    if (hidden) {
        hidden.classList.toggle('d-none', !state.hidden);
        const why = state.hiddenReason ? ' Reason given: ' + state.hiddenReason : '';
        hidden.textContent = state.hidden ? 'An administrator has hidden your page, so nobody can see it.' + why : '';
    }
    if (list) {
        list.textContent = '';
        const links = Array.isArray(state.links) ? state.links : [];
        links.forEach((l, i) => {
            const wrap = document.createElement('div');
            wrap.className = 'form-check small';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input';
            input.id = 'public-profile-link-' + i;
            input.value = String(l.shareId);
            input.checked = !!l.shown;
            input.setAttribute('data-public-profile-link', '1');
            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = input.id;
            label.textContent = (l.name && String(l.name).trim() !== '' ? l.name : 'Untitled set list') + ' (' + Number(l.songCount || 0) + ' songs)';
            wrap.append(input, label);
            list.appendChild(wrap);
        });
        if (none) none.classList.toggle('d-none', links.length !== 0);
    }
}

async function load(card) {
    try {
        const res = await apiFetch(ENDPOINT, { auth: true });
        if (!res.ok) { card.classList.add('d-none'); return; }
        drawState(card, await readJson(res));
    } catch (_e) {
        card.classList.add('d-none');
    }
}

function bind(card) {
    card.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const btn = card.querySelector('#public-profile-save');
        const accept = card.querySelector('#public-profile-accept');
        const body = buildUpdateBody({
            handle: card.querySelector('#public-profile-handle')?.value || '',
            isPublic: !!card.querySelector('#public-profile-on')?.checked,
            acceptUsername: !!accept?.checked,
            shareIds: Array.from(card.querySelectorAll('[data-public-profile-link]:checked')).map((c) => c.value),
        });
        if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
        try {
            const res = await apiFetch(UPDATE_ENDPOINT, {
                method: 'POST', auth: true,
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            });
            const data = await readJson(res);
            if (res.ok) {
                accept?.closest('#public-profile-accept-wrap')?.classList.add('d-none');
                if (accept) accept.checked = false;
                drawState(card, data?.state);
                say(card, body.isPublic ? 'Saved. Your page is on.' : 'Saved. Your page is off.', 'success');
            } else {
                const reason = data?.reason ?? null;
                if (reason === 'handle_is_username') card.querySelector('#public-profile-accept-wrap')?.classList.remove('d-none');
                say(card, saveMessageFor(res.status, reason), 'danger');
            }
        } catch (_e) {
            say(card, 'You seem to be offline. Please try again when you are back online.', 'danger');
        } finally {
            if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
        }
    });
}

/** Entry point for Settings: call after the settings fragment is in the DOM. Safe to call again on every visit. */
export function bootPublicProfileCard() {
    const card = document.querySelector('[data-public-profile-card]');
    if (!card) { boundCard = null; return; }
    if (boundCard !== card) {
        boundCard = card;
        bind(card);
        /* The document outlives every page swap, so the previous listener is removed first (same care as account-data.js). */
        if (authListener) document.removeEventListener(EVT_AUTH_CHANGED, authListener);
        authListener = () => {
            if (!card.isConnected) { boundCard = null; return; }
            if (window.iHymnsApp?.userAuth?.isLoggedIn?.()) load(card);
        };
        document.addEventListener(EVT_AUTH_CHANGED, authListener);
    }
    if (window.iHymnsApp?.userAuth?.isLoggedIn?.()) load(card);
}
