/* ==========================================================================
 *  export-churches.js — how the browser fetches the person's churches for
 *  their export settings (#2486, #2569). The waiting and caching are in
 *  manage/editor/export-churches.js (window.iHymnsExportChurches).
 *
 *  Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * ========================================================================== */

/* Side effect only: sets window.iHymnsExportChurches. */
import '../../manage/editor/export-churches.js';
import { apiFetch } from '../utils/api-client.js';
import { STORAGE_AUTH_TOKEN } from '../constants.js';

/* Signed out answers none; any other failure is "could not be read". */
async function readChurches() {
    let signedIn = false;
    try { signedIn = !!localStorage.getItem(STORAGE_AUTH_TOKEN); } catch (_e) { /* storage blocked */ }
    /* The admin pages sign in by cookie. A signed-out visitor elsewhere is not asked about. */
    if (!signedIn && !String(window.location?.pathname || '').startsWith('/manage/')) { return []; }
    const res = await apiFetch('/api?action=my_organisations', {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', auth: true,
    });
    if (res.status === 401) { return []; }
    if (!res.ok) { throw new Error('HTTP ' + res.status); }
    const data = await res.json();
    return data.organisations || [];
}

if (typeof window !== 'undefined') { window.iHymnsExportChurches?.setLoader(readChurches); }
