/**
 * iHymns — the one loader for SortableJS, the drag-and-drop library (#448, #1647)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: fetch the library that lets you drag things into order, the first time
 * something needs it. Used by the card layout and the tag builder (#2486).
 *
 * Detail: moved out of js/modules/card-layout.js unchanged in behaviour.
 * tests/test-vendor-sri.js ties the version and hash below to config.php and
 * tools/download-vendor.sh.
 */

/* SortableJS load parameters (#1647).
 *
 * These MUST stay in step with APP_CONFIG['libraries']['sortablejs'] in
 * includes/config.php, which is the registry download-vendor.sh reads. This
 * module cannot read PHP config, so the values are duplicated here and
 * tests/test-vendor-sri.js asserts the two copies agree — "two lists that must
 * match with nothing enforcing it" is a failure mode this codebase has hit
 * repeatedly, so the guard is the tie. */
const SORTABLE_VERSION = '1.15.2';
const SORTABLE_CDN = 'https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js';
const SORTABLE_SRI = 'sha384-BSxuMLxX+FCbTdYec3TbXlnMGEEM2QXTFdtDaveen71o+jswm2J36+xFqp8k4VHM';
const SORTABLE_LOCAL = '/vendor/sortablejs/Sortable.min.js';

/**
 * Inject one <script> and resolve when it has run.
 *
 * @param {string}  src        URL to load.
 * @param {?string} integrity  SRI hash, or null for the same-origin fallback.
 * @returns {Promise<any>} resolves with window.Sortable
 */
function injectSortable(src, integrity) {
    return new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src;
        if (integrity) {
            s.integrity = integrity;
            /* SRI on a cross-origin script REQUIRES crossorigin, or the browser
               cannot read the body to hash it and blocks the load outright.
               https://developer.mozilla.org/en-US/docs/Web/Security/Subresource_Integrity */
            s.crossOrigin = 'anonymous';
        }
        s.onload = () => (window.Sortable
            ? resolve(window.Sortable)
            : reject(new Error('SortableJS loaded but did not define window.Sortable')));
        s.onerror = () => reject(new Error(`Failed to load SortableJS from ${src}`));
        document.head.appendChild(s);
    });
}

let _sortablePromise = null;

/**
 * Lazily load SortableJS: pinned CDN with SRI, falling back to the vendored copy.
 *
 * ELI5: fetch the drag-and-drop library from the fast public copy, but check it
 * hasn't been tampered with — and if that check fails, use our own copy instead
 * of giving up.
 *
 * WHY THE FALLBACK IS THE POINT (#1647)
 * -------------------------------------
 * This load previously had NO integrity attribute, with a comment saying SRI
 * would be added "when we pin the CDN version" — while the URL was already
 * pinned at @1.15.2. The stated precondition had been met; the follow-through
 * hadn't. The real history is in the comment it replaced: a PLACEHOLDER hash
 * was committed once, silently blocked the script, and killed the entire
 * reorder feature, so SRI was removed rather than computed correctly.
 *
 * That is why the fallback matters more than the hash. With only a CDN load, a
 * wrong or stale hash is indistinguishable from a dead feature — which is
 * exactly what happened, and exactly what would discourage the next person from
 * re-adding SRI. With the vendored copy behind it, a hash mismatch degrades to
 * a working same-origin load. The security control becomes safe to keep.
 *
 * The fallback needs no integrity of its own: it is same-origin, so it is
 * covered by the CSP's `self` and by whatever trust the origin already has.
 * Note the vendored file is fetched at deploy time by tools/download-vendor.sh,
 * which does not itself verify a hash — worth knowing, and tracked separately.
 *
 * Without this, a jsDelivr compromise executes arbitrary JavaScript in the
 * PUBLIC origin for any signed-in user who opens card-layout edit mode. The
 * ihymns_auth cookie is HttpOnly so the token is not readable, but same-origin
 * API calls carry it automatically — injected script could drive every
 * state-changing endpoint as the victim, including an admin on the dashboard.
 * Exploitability is low (it needs a supply-chain event); blast radius is the
 * whole origin.
 *
 * @returns {Promise<any>} resolves with window.Sortable
 */
export function loadSortable() {
    if (window.Sortable) return Promise.resolve(window.Sortable);
    if (_sortablePromise) return _sortablePromise;

    _sortablePromise = injectSortable(SORTABLE_CDN, SORTABLE_SRI)
        .catch((cdnErr) => {
            /* Reached on a genuine network failure, on a CSP refusal, and on an
               SRI mismatch — the browser reports all three as an error event on
               the element, with no way to tell them apart from script. Logged
               rather than swallowed: under /manage there is no client error
               monitor (#1587), so a silent fallback would hide a real
               supply-chain signal behind a feature that merely kept working. */
            console.warn(
                `[sortable] SortableJS ${SORTABLE_VERSION} failed from the CDN `
                + `(network, CSP, or SRI mismatch) — falling back to ${SORTABLE_LOCAL}.`,
                cdnErr
            );
            return injectSortable(SORTABLE_LOCAL, null);
        });

    /* Do not cache a rejection: if BOTH sources fail, the next attempt should
       retry rather than replay the failure forever. */
    _sortablePromise = _sortablePromise.catch((err) => {
        _sortablePromise = null;
        throw err;
    });

    return _sortablePromise;
}
