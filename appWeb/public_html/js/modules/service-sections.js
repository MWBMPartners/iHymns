/**
 * service-sections.js — which section of a song a church-service "section number" means (#2423, D-135)
 *
 * ELI5: when the leader taps "Verse 2", the service sends a NUMBER, not the words. Everyone who gets that
 * number (the leader's own chips, the big screen that shows the words) must count the song's sections in the
 * SAME order, or the number points at the wrong verse. This file is the one place that order is worked out,
 * and the one place a section's name is worked out, so the leader's buttons and the big screen cannot disagree.
 *
 * DETAILED — moved out of js/modules/service-broadcast.js (`_projectSections` / `_sectionLabel`) so the
 * broadcaster and js/modules/service-screen-words.js both import it (rule #22/#35). Pure functions, no DOM.
 *
 *   projectSections(song) — the order includes/pages/song.php renders `.lyric-component`: when the song has
 *     an `arrangement` (indices into its components, possibly reordered, repeated or sparse) the render order is
 *     `arrangement.map(i => components[i])` minus holes; otherwise the raw component order (#160).
 *   sectionLabel(component, i) — mirrors song.php's label: a curator's custom `label` wins (#1860), else
 *     "Chorus" for refrain, "Verse 2" and so on; number 0 or absent gives no number.
 *
 * Guard: tests/test-service-sections-shared.js (every place a broadcast section number becomes a section
 * must import this file).
 */

/**
 * The song's components in the order the song page shows them.
 * @param {?{components?:Array, arrangement?:Array<number>}} song
 * @returns {Array<object>}
 */
export function projectSections(song) {
    const comps = (song && song.components) || [];
    const arr = song && Array.isArray(song.arrangement) ? song.arrangement : null;
    if (arr && arr.length) {
        return arr.map((i) => comps[i]).filter((c) => c !== undefined && c !== null);
    }
    return comps;
}

/**
 * A person-readable name for one section.
 * @param {?{label?:?string, type?:string, number?:number}} c
 * @param {number} i  zero-based position (used only for the last-resort name)
 * @returns {string}
 */
export function sectionLabel(c, i) {
    const custom = (c && c.label != null) ? String(c.label).trim() : '';
    if (custom !== '') { return custom; }
    let type = String((c && c.type) || 'verse').toLowerCase();
    if (type === 'refrain') { type = 'chorus'; }
    let label = type.charAt(0).toUpperCase() + type.slice(1);
    const n = c && c.number;
    if (n !== undefined && n !== null && Number(n) > 0) { label += ' ' + Number(n); }
    return label || ('Section ' + (i + 1));
}
