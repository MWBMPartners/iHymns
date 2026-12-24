/**
 * iHymns — "Secure your account" page controller (#2300, plan phase W4)
 *
 * ELI5: runs the one button on /account-security, the page a security email's "This wasn't me" link
 * opens. Opening the page does nothing; pressing the button asks the server to sign everything out,
 * put an old email address back if that was the change, and email a new-password link.
 *
 * DETAILED: a real ES module imported from router.js's afterPageLoad() (rule #30). The link's token is
 * read from the address bar, never sent on page load. The answer is read by HTTP status plus the
 * machine `reason` word (rule #35), never by the server's sentence. The reason list below is checked
 * against includes/account_security_notice.php by tests/php/test-account-security.php.
 */

import { apiFetch } from '../utils/api-client.js';

/** Same words as ACCOUNT_SECURITY_REASONS in includes/account_security_notice.php. */
export const ACCOUNT_SECURITY_REASONS = ['secured', 'link_invalid', 'link_unusable', 'rate_limited', 'try_again'];

/** The address parameter the emailed link uses. */
export const ACCOUNT_SECURITY_PARAM = 'token';

const TOKEN_SHAPE = /^[a-f0-9]{64}$/;

/** Words for the answer, from status + reason. */
export function describeAnswer(status, body) {
    const reason = body && typeof body.reason === 'string' ? body.reason : '';
    if (status === 200 && reason === 'secured') {
        const parts = ['Your account is secured. You have been signed out everywhere.'];
        if (body.email_restored) { parts.push('Your earlier email address has been put back.'); }
        if (body.deletion_cancelled) { parts.push('The request to delete your account has been cancelled.'); }
        if (body.reset_link_sent) {
            parts.push('We have emailed you a link to choose a new password.');
        } else {
            parts.push('We could not email you a password link. Please use "Forgot password?" on the sign-in window, or ask the site administrator.');
        }
        return { ok: true, text: parts.join(' ') };
    }
    if (status === 410 && reason === 'link_unusable') {
        return { ok: false, text: 'This link has expired or has already been used. If you still need help, use "Forgot password?" on the sign-in window.' };
    }
    if (status === 400 && reason === 'link_invalid') {
        return { ok: false, text: 'This link is not complete. Please open it again from your email.' };
    }
    if (status === 429 && reason === 'rate_limited') {
        return { ok: false, text: 'Too many tries. Please wait a little and try again.' };
    }
    return { ok: false, text: 'Something went wrong. Please try again in a moment.' };
}

export function bootAccountSecurityPage() {
    const page = document.querySelector('.page-account-security');
    if (!page) { return; }
    const button = page.querySelector('[data-account-security-button]');
    const ready = page.querySelector('[data-account-security-ready]');
    const unusable = page.querySelector('[data-account-security-unusable]');
    const result = page.querySelector('[data-account-security-result]');
    const token = (new URLSearchParams(window.location.search).get(ACCOUNT_SECURITY_PARAM) || '').trim();

    if (!TOKEN_SHAPE.test(token)) {
        ready?.classList.add('d-none');
        unusable?.classList.remove('d-none');
        return;
    }
    if (!button || button.dataset.bound === '1') { return; }
    button.dataset.bound = '1';

    button.addEventListener('click', async () => {
        button.disabled = true;
        if (result) { result.textContent = 'Working…'; }
        let status = 0;
        let body = null;
        try {
            const res = await apiFetch('/api?action=account_security_report', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ token }),
            });
            status = res.status;
            body = await res.json().catch(() => null);
        } catch {
            status = 0;
        }
        const answer = describeAnswer(status, body);
        if (result) { result.textContent = answer.text; }
        if (answer.ok) {
            button.classList.add('d-none');
        } else {
            button.disabled = false;
        }
    });
}
