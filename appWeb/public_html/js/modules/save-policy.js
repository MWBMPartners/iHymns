/**
 * iHymns — save-policy.js: read the editor save policy (#2287)
 *
 * ELI5: the admin footer puts one small JSON note on every admin page saying
 * whether auto-save is switched on for this site and how long it waits. This
 * file reads that note. If the note is missing or garbled, the answer is "auto-save
 * off, wait 15 seconds", which is the safe answer (decision D-024).
 *
 * DETAILED: the PHP twin is `includes/editor_save_policy.php`; the numbers
 * 10, 120 and 15 are repeated here and kept equal by
 * `tests/php/test-editor-autosave-setting.php` (rule #35). The wait is clamped
 * again here so a hand-edited page cannot make it 0.
 *
 * @see docs/plans/editor-safety-and-timezones-2286.md  section 2.1
 */

export const SAVE_POLICY_ELEMENT_ID = 'ihymns-save-policy';
export const AUTOSAVE_DELAY_MIN_SECONDS = 10;
export const AUTOSAVE_DELAY_MAX_SECONDS = 120;
export const AUTOSAVE_DELAY_DEFAULT_SECONDS = 15;

/**
 * @param {Document} [doc]
 * @returns {{autoSave: boolean, delayMs: number, userId: number}}
 */
export function readSavePolicy(doc = document) {
    const fallback = { autoSave: false, delayMs: AUTOSAVE_DELAY_DEFAULT_SECONDS * 1000, userId: 0 };
    try {
        const el = doc.getElementById(SAVE_POLICY_ELEMENT_ID);
        if (!el) { return fallback; }
        const data = JSON.parse(el.textContent || '');
        if (data === null || typeof data !== 'object') { return fallback; }
        let secs = Number(data.delaySeconds);
        if (!Number.isFinite(secs)) { secs = AUTOSAVE_DELAY_DEFAULT_SECONDS; }
        secs = Math.round(secs);
        secs = Math.max(AUTOSAVE_DELAY_MIN_SECONDS, Math.min(AUTOSAVE_DELAY_MAX_SECONDS, secs));
        const uid = Number(data.userId);
        return {
            autoSave: data.autoSave === true,
            delayMs: secs * 1000,
            userId: Number.isInteger(uid) && uid > 0 ? uid : 0,
        };
    } catch (_e) {
        return fallback;
    }
}
