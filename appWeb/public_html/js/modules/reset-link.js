/**
 * reset-link.js - read a sign-in help link whose secret is after the "#"
 * ============================================================================
 * #2300 phase W3 (helping a person with no email back in).
 *
 * ELI5
 * ----
 * A link that an administrator makes for someone looks like `/login#reset_token=...`. The part after the
 * "#" is never sent to a server, so the secret cannot end up in a server log or a link preview. This
 * picks the secret out of the address bar and then removes it from the address bar at once, so it is not
 * left on screen or in the history.
 *
 * Detailed
 * --------
 * It must run BEFORE the router starts: the router rewrites the address (it drops everything after the
 * path on first load and again on the /login route), which would throw the "#" part away before the sign-in
 * code looked at it. user-auth.js therefore calls this once when the module is loaded, and keeps the answer
 * until the sign-in window has used it. The emailed link keeps its older form (`/login?reset_token=...`),
 * which user-auth.js still reads from the query string.
 *
 * @module modules/reset-link
 */

/** The name of the secret in the part after "#". Must equal the one the server writes (includes/password_reset_admin.php). */
export const RESET_HASH_PARAM = 'reset_token';

/** What a secret may look like (letters, digits, dash, underscore; never long). */
const TOKEN_SHAPE = /^[A-Za-z0-9_-]{16,128}$/;

/**
 * Take the secret out of the address, and take it off the address bar.
 *
 * @param {{hash?: string, pathname?: string, search?: string}} loc  window.location (or a stand-in)
 * @param {{state?: unknown, replaceState?: Function}} hist  window.history (or a stand-in)
 * @returns {string} the secret, or '' when there is none or it is not shaped like one
 */
export function takeResetTokenFromHash(loc, hist) {
    const raw = typeof loc?.hash === 'string' ? loc.hash : '';
    if (raw.length < 2) return '';
    let value = '';
    let found = false;
    try {
        const params = new URLSearchParams(raw.slice(1));
        if (params.has(RESET_HASH_PARAM)) {
            found = true;
            value = (params.get(RESET_HASH_PARAM) || '').trim();
        }
    } catch (_e) { return ''; }
    if (!found) return '';
    /* Remove the whole "#..." part, whatever the secret was, so nothing is left behind. */
    try { hist?.replaceState?.(hist.state ?? {}, '', (loc.pathname || '/') + (loc.search || '')); } catch (_e) { /* the address bar keeps it: nothing more to do */ }
    return TOKEN_SHAPE.test(value) ? value : '';
}

/**
 * A link pasted into a sign-in tab that is ALREADY open changes only the part after "#", so the page does not reload and
 * the capture at load time never sees it. This listens for that change, takes the secret off the address bar the same way,
 * and hands it to `onToken` (which opens the reset window). Safe to call twice.
 *
 * @param {Window} win  window (or a stand-in with addEventListener, location and history)
 * @param {(token: string) => void} onToken
 * @returns {boolean} true when the listener was added by this call
 */
export function installResetHashListener(win, onToken) {
    if (!win || typeof win.addEventListener !== 'function' || win.__ihymnsResetHashListener) return false;
    win.__ihymnsResetHashListener = true;
    win.addEventListener('hashchange', () => {
        const token = takeResetTokenFromHash(win.location, win.history);
        if (token) onToken(token);
    });
    return true;
}

/**
 * The page shell (index.php) moves a "#reset_token=..." secret out of the address bar before any analytics script runs, and
 * leaves it in `window.__ihymnsResetHash` for this module. Take it once.
 *
 * @param {{__ihymnsResetHash?: string}} win
 * @returns {string} the secret, or '' when there is none or it is not shaped like one
 */
export function takeStashedResetToken(win) {
    const raw = typeof win?.__ihymnsResetHash === 'string' ? win.__ihymnsResetHash : '';
    try { delete win.__ihymnsResetHash; } catch (_e) { /* nothing to delete */ }
    if (raw.length < 2) return '';
    try {
        const value = (new URLSearchParams(raw.replace(/^#/, '')).get(RESET_HASH_PARAM) || '').trim();
        return TOKEN_SHAPE.test(value) ? value : '';
    } catch (_e) { return ''; }
}
