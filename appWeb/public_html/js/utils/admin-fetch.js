/**
 * iHymns — shared "you were signed out" handling for admin scripts (#2395)
 *
 * ELI5: an admin page that saves with a script used to treat the sign-in page as
 * if it were an answer ("saved!") and reload, throwing the typing away. This
 * helper recognises the signed-out case, says so in plain words, and leaves the
 * page exactly as it is so nothing typed is lost.
 *
 * Detail: signed-out = HTTP 401 (what the server now sends to scripts) or a
 * redirect that ended on /manage/login. A 403 is NOT signed-out (it means "not
 * allowed"). A "200" whose body is a web page and not JSON is NOT signed-out
 * either (review small item 10): it is an UNEXPECTED reply (an error page, a
 * proxy page, a maintenance page) and gets its own message. Judged by HTTP
 * status and redirect target, never by the wording of an error (rule #35).
 *
 *   const r = await window.iHymnsAdminFetch(url, init);
 *   if (r.signedOut) return;          // message already shown; the page is untouched
 *
 * Docs: https://developer.mozilla.org/en-US/docs/Web/API/Response/redirected
 */
export const SIGNED_OUT_MESSAGE =
    'You have been signed out. Your changes are still on this page. Sign in again (in another tab if you like), then press Save again.';

export const UNEXPECTED_MESSAGE =
    'The server sent back something unexpected, so the save may not have worked. Your changes are still on this page. Check the page, then press Save again.';

export function adminResponseSignedOut(r) {
    if (!r) return false;
    if (r.status === 401) return true;
    return !!r.redirected && /\/manage\/login(\?|$|#)/.test(String(r.url || ''));
}

/** A 200 whose body is a web page, not JSON: not a sign-out, and not a save either. */
export function adminResponseUnexpected(r) {
    if (!r || adminResponseSignedOut(r)) return false;
    const ct = r.headers && typeof r.headers.get === 'function' ? String(r.headers.get('content-type') || '') : '';
    return !!r.ok && ct !== '' && !/json/i.test(ct);
}

/** fetch() that reports a sign-out instead of pretending it worked. Never reloads the page. */
export async function adminFetch(url, init = {}, fetchImpl = (typeof fetch === 'function' ? fetch : null)) {
    const r = await fetchImpl(url, init);
    if (adminResponseSignedOut(r)) {
        try {
            const t = typeof window !== 'undefined' ? window.iHymnsToast : null;
            if (t && typeof t.show === 'function') t.show(SIGNED_OUT_MESSAGE, 'error');
        } catch (_e) { /* the returned flag is still honest */ }
        return { ok: false, status: 401, signedOut: true, json: async () => ({}), text: async () => '' };
    }
    if (adminResponseUnexpected(r)) {
        /* Not ok, so every caller's own "Save failed" branch runs; its toast shows this message. */
        return { ok: false, status: r.status, signedOut: false, unexpected: true, json: async () => ({ error: UNEXPECTED_MESSAGE }), text: async () => '' };
    }
    return r;
}

if (typeof window !== 'undefined') {
    window.iHymnsAdminFetch = adminFetch;
}
