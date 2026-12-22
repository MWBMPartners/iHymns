/**
 * iHymns — Shared admin-side toast utility
 *
 * Single source of truth for non-blocking "your action was noticed"
 * notifications across every admin surface. Before this module the
 * codebase carried two independent implementations (editor/editor.js
 * showToast(), js/app.js this.showToast()) and most admin pages had
 * no toast at all — silent UX feedback was the norm.
 *
 * Exposed on `window.iHymnsToast`:
 *   show(message, type, duration, action)  → bootstrap.Toast instance | null
 *
 * Parameters:
 *   message  — plain text (rendered as textContent, no HTML injection risk)
 *   type     — 'info' (default) | 'success' | 'warning' | 'error'
 *              Maps to Bootstrap's text-bg-{info,success,warning,danger}.
 *   duration — ms before autohide. 0 keeps the toast pinned. Default 4000.
 *   action   — optional {actionLabel, onAction} (#2289): adds one button inside the
 *              toast (used for "Undo"). Pressing it runs onAction() and closes the
 *              toast. The label is plain text. Existing callers pass nothing and
 *              are unchanged.
 *
 * Container: looks up `#toast-container`. If absent (most admin pages
 * don't ship one yet) it's lazily created and pinned bottom-right with
 * a z-index that beats Bootstrap's modal backdrop (1090). Pages that
 * already declare a #toast-container (notably manage/editor/index.php)
 * keep using theirs unchanged.
 *
 * Falls back to console.warn() if Bootstrap's JS hasn't loaded yet —
 * never throws.
 */

(function () {
    'use strict';

    function ensureContainer() {
        var c = document.getElementById('toast-container');
        if (c) return c;
        c = document.createElement('div');
        c.id = 'toast-container';
        c.className = 'toast-container position-fixed bottom-0 end-0 p-3';
        /* 11000 sits above Bootstrap's modal (1055) + modal-backdrop
           (1050) so the toast remains visible when fired from an
           open edit drawer. */
        c.style.zIndex = '11000';
        document.body.appendChild(c);
        return c;
    }

    function variantClass(type) {
        switch (type) {
            case 'success': return 'text-bg-success';
            case 'warning': return 'text-bg-warning';
            case 'error':
            case 'danger':  return 'text-bg-danger';
            case 'info':
            default:        return 'text-bg-info';
        }
    }

    /**
     * L1 (a11y audit 2026-08-30, WCAG 1.4.11 non-text contrast): Bootstrap's
     * close icon is a plain SVG masked by currentColor — `btn-close-white`
     * inverts it to white, meant for a DARK toast background. This module
     * used to add that class unconditionally, but the warning
     * (`text-bg-warning`, amber #ffc107) and info/default
     * (`text-bg-info`, cyan #0dcaf0) variants are LIGHT/BRIGHT — a white X
     * there measures 1.63:1 and 1.96:1, both well under the 3:1 floor a
     * graphical UI control needs. The plain (unmodified) `btn-close` icon
     * is dark and reads correctly on both of those; success/error/danger
     * keep their existing dark backgrounds, where white-on-dark passes.
     * @link https://www.w3.org/WAI/WCAG21/Understanding/non-text-contrast.html
     *
     * @param {string} type same values variantClass() accepts.
     * @returns {boolean} true when the white-icon modifier should be added.
     */
    function needsWhiteClose(type) {
        switch (type) {
            case 'success':
            case 'error':
            case 'danger':  return true;
            case 'warning':
            case 'info':
            default:        return false;
        }
    }

    function show(message, type, duration, action) {
        if (typeof bootstrap === 'undefined' || !bootstrap.Toast) {
            /* JS bundle didn't load — degrade silently rather than
               throwing, since callers (dedup detection, save handlers)
               shouldn't crash a save flow over a missing notification. */
            if (window && window.console) console.warn('[iHymnsToast]', message);
            return null;
        }
        var container = ensureContainer();
        var dur = (duration === 0) ? 0 : (Number(duration) || 4000);
        var toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center ' + variantClass(type) + ' border-0';
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'polite');
        toastEl.setAttribute('aria-atomic', 'true');

        var flex = document.createElement('div');
        flex.className = 'd-flex';

        var body = document.createElement('div');
        body.className = 'toast-body';
        body.textContent = String(message == null ? '' : message);

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'btn-close' + (needsWhiteClose(type) ? ' btn-close-white' : '') + ' me-2 m-auto';
        closeBtn.setAttribute('data-bs-dismiss', 'toast');
        closeBtn.setAttribute('aria-label', 'Close');

        flex.appendChild(body);
        var hasAction = !!(action && action.actionLabel && typeof action.onAction === 'function');
        var actionBtn = null;
        if (hasAction) {
            actionBtn = document.createElement('button');
            actionBtn.type = 'button';
            actionBtn.className = 'btn btn-sm ' + (needsWhiteClose(type) ? 'btn-outline-light' : 'btn-outline-dark') + ' my-auto me-2 toast-action';
            actionBtn.textContent = String(action.actionLabel);
            flex.appendChild(actionBtn);
        }
        flex.appendChild(closeBtn);
        toastEl.appendChild(flex);
        container.appendChild(toastEl);

        var instance = new bootstrap.Toast(toastEl, {
            delay: dur > 0 ? dur : 0,
            autohide: dur > 0,
        });
        toastEl.addEventListener('hidden.bs.toast', function () {
            toastEl.remove();
        });
        if (hasAction) {
            actionBtn.addEventListener('click', function () {
                try { action.onAction(); } finally { instance.hide(); }
            });
        }
        instance.show();
        return instance;
    }

    window.iHymnsToast = { show: show };
})();
