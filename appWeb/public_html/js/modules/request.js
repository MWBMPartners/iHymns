/**
 * iHymns — Missing Song Request Module (#107)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Provides a form for users to report missing songs or request additions.
 * Generates a mailto: link with pre-filled subject and body. Includes
 * client-side rate limiting (one submission per minute).
 *
 * NAMED `SongRequest`, NOT `Request` (#1620). The old name shadowed the global
 * Fetch-API `Request` constructor in every module that imported it — harmless
 * while nobody constructed one, but `fetch()` accepts `string | URL | Request`,
 * so `new Request(url, init)` in such a module would silently build a song-
 * request form instead, with a failure mode that reads as nonsense. Renamed
 * while #1031 was already reasoning about Request semantics.
 * https://developer.mozilla.org/en-US/docs/Web/API/Request
 */

import { apiFetch } from '../utils/api-client.js';
/* #947/#340 — dormant CAPTCHA widget for the quick-request modal (the second
   song_request_submit surface beside the /request page). No-op unless the
   'song_request' form is ticked + a provider configured. */
import { captchaRequired, mountCaptcha, isCaptchaRefusal, CAPTCHA_BODY_KEY } from './captcha-widget.js';
import { bindNotifyTick } from './request-notify-tick.js';   /* #2300 W13 */

export class SongRequest {
    /**
     * @param {object} app Reference to the main iHymnsApp instance
     */
    constructor(app) {
        this.app = app;

        /** @type {number} Timestamp of last submission (rate limiting) */
        this.lastSubmitTime = 0;

        /** @type {number} Minimum interval between submissions (ms) */
        this.rateLimitMs = 60000;

        /** @type {string} Contact email for song requests */
        this.contactEmail = app.config.contactEmail || 'support@ihymns.app';
    }

    /** Initialise — nothing needed on startup */
    init() {}

    /**
     * Show the missing song request modal.
     * @param {string} [prefillTitle] Optional pre-filled song title from search query
     */
    showRequestModal(prefillTitle = '') {
        document.getElementById('request-song-modal')?.remove();

        const modal = document.createElement('div');
        modal.id = 'request-song-modal';
        modal.className = 'modal fade';
        modal.tabIndex = -1;
        modal.setAttribute('aria-label', 'Request a missing song');

        modal.innerHTML = `
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-paper-plane me-2" aria-hidden="true"></i>
                            Request a Song
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted small mb-3">
                            Can't find a song? Let us know and we'll try to add it.
                        </p>
                        <form id="request-song-form" novalidate>
                            <div class="mb-3">
                                <label for="request-title" class="form-label fw-semibold">
                                    Song Title <span class="text-danger">*</span>
                                </label>
                                <input type="text" class="form-control" id="request-title"
                                       value="${this.escapeAttr(prefillTitle)}"
                                       placeholder="e.g. Amazing Grace" required>
                            </div>
                            <div class="mb-3">
                                <label for="request-songbook" class="form-label fw-semibold">
                                    Songbook <small class="text-muted fw-normal">(optional)</small>
                                </label>
                                <input type="text" class="form-control" id="request-songbook"
                                       placeholder="e.g. Church Praise, Junior Praise">
                            </div>
                            <div class="mb-3">
                                <label for="request-notes" class="form-label fw-semibold">
                                    Additional Notes <small class="text-muted fw-normal">(optional)</small>
                                </label>
                                <textarea class="form-control" id="request-notes" rows="3"
                                          placeholder="Any extra details (song number, author, first line...)"></textarea>
                            </div>
                            <div class="mb-3">
                                <label for="request-email" class="form-label fw-semibold">
                                    Your Email <small class="text-muted fw-normal">(optional)</small>
                                </label>
                                <input type="email" class="form-control" id="request-email"
                                       placeholder="So we can let you know when it's added">
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" id="request-notify" disabled aria-describedby="request-notify-hint">
                                    <label class="form-check-label" for="request-notify">Tell me when this changes</label>
                                    <div id="request-notify-hint" class="form-text">Off unless you tick it. It needs your email above.</div>
                                </div>
                            </div>
                            <!-- #947/#340 — CAPTCHA host (markup only). Mounted
                                 on show only when 'song_request' is gated. -->
                            <div id="request-modal-captcha" class="mb-2"></div>
                        </form>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="request-submit-btn">
                            <i class="fa-solid fa-paper-plane me-1" aria-hidden="true"></i>
                            Send Request
                        </button>
                    </div>
                </div>
            </div>`;

        document.body.appendChild(modal);
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();

        /* #947/#340 — mount the challenge into the modal host when gated.
           Dormant no-op otherwise (captchaRequired() false → no widget, no
           token). The handle is read in handleSubmit(). */
        this._captchaWidget = null;
        if (captchaRequired('song_request')) {
            const host = modal.querySelector('#request-modal-captcha');
            if (host) {
                mountCaptcha(host, 'song_request').then((h) => { this._captchaWidget = h; });
            }
        }

        bindNotifyTick(modal.querySelector('#request-email'), modal.querySelector('#request-notify'));   /* #2300 W13 */

        /* Submit handler */
        modal.querySelector('#request-submit-btn')?.addEventListener('click', () => {
            this.handleSubmit(bsModal);
        });

        /* Clean up on close */
        modal.addEventListener('hidden.bs.modal', () => { this._captchaWidget = null; modal.remove(); });
    }

    /**
     * Handle form submission — POST to the DB-backed song-request endpoint
     * (#711). Previously this built a mailto: and fired a success toast
     * unconditionally, so submissions were never logged (and on devices with no
     * mail client, nothing happened at all). Now it uses the same
     * song_request_submit endpoint + offline-safe contract as the /request page,
     * and only confirms success on a real server `ok`.
     * @param {object} bsModal Bootstrap modal instance
     */
    async handleSubmit(bsModal) {
        const title = document.getElementById('request-title')?.value.trim();
        const songbook = document.getElementById('request-songbook')?.value.trim();
        const notes = document.getElementById('request-notes')?.value.trim();
        const email = document.getElementById('request-email')?.value.trim();

        /* Validate required field */
        if (!title) {
            document.getElementById('request-title')?.classList.add('is-invalid');
            document.getElementById('request-title')?.focus();
            return;
        }

        /* Rate limiting */
        const now = Date.now();
        if (now - this.lastSubmitTime < this.rateLimitMs) {
            const waitSecs = Math.ceil((this.rateLimitMs - (now - this.lastSubmitTime)) / 1000);
            this.app.showToast(`Please wait ${waitSecs}s before submitting another request`, 'warning', 3000);
            return;
        }

        /* Record submission time for client-side rate limiting (the server also
           rate-limits by IP). Set before the request so rapid clicks throttle. */
        this.lastSubmitTime = now;

        /* POST to the DB-backed endpoint — same contract as the /request page.
           `website` is the honeypot (must stay empty for a real submission). */
        /* #947/#340 — attach the challenge answer when the widget is mounted. */
        const notifyRequester = document.getElementById('request-notify')?.checked === true;   /* #2300 W13 — off unless ticked */
        const body = { title, songbook, details: notes || '', email: email || '', notifyRequester, website: '' };
        if (this._captchaWidget) { body[CAPTCHA_BODY_KEY] = this._captchaWidget.getToken(); }

        try {
            const res = await apiFetch('/api?action=song_request_submit', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data || !data.ok) {
                /* #947/#340 — a CAPTCHA refusal (status + reason, never prose):
                   reset the widget and show the SERVER's message so the user
                   knows to solve the challenge, rather than the generic toast. */
                if (isCaptchaRefusal(res.status, data)) {
                    this._captchaWidget?.reset();
                    this.app.showToast((data && data.error) || 'Please complete the verification challenge.', 'warning', 5000);
                    return;
                }
                throw new Error((data && data.error) || 'Request failed.');
            }
            /* Only now — on a real server OK — do we confirm success. */
            bsModal.hide();
            const ref = data.trackingId ? ` (Reference #${data.trackingId})` : '';
            this.app.showToast(`Request received${ref}. Thank you!`, 'success', 4000);
        } catch (err) {
            this.app.showToast('Could not submit your request — please try again.', 'error', 4000);
        }
    }

    /**
     * Escape a string for use in an HTML attribute value.
     * @param {string} str
     * @returns {string}
     */
    escapeAttr(str) {
        const div = document.createElement('div');
        div.textContent = str || '';
        return div.innerHTML.replace(/"/g, '&quot;');
    }
}
