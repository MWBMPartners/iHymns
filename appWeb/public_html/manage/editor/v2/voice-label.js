/**
 * iHymns — how a voice will read to singers (#2597)
 *
 * Copyright (c) 2027 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the Voices panel shows "Readers will see: Lead: Anna Smith" before
 * anything is saved. This works that line out.
 *
 * Detail: the same rule as vocalPartsDisplayLabel() in includes/vocal_parts.php.
 * The two are held together by tests/php/fixtures/vocal-label-cases.json, which
 * tests/test-voice-label.js and tests/php/test-vocal-parts-vocab.php both run.
 * No page access here, so it can be tested on its own.
 */

/**
 * @param {Object}  o
 * @param {boolean} [o.personOnly] true when no role was chosen
 * @param {string}  [o.kindLabel]  the chosen role's ordinary word
 * @param {string}  [o.label]      the part's own wording, if it has one
 * @param {string}  [o.person]     the musician's or typed name
 * @param {boolean} [o.echo]       marked as echo / background
 * @returns {string} '' when there is nothing to show
 */
export function voiceShownAs({ personOnly = false, kindLabel = '', label = '', person = '', echo = false } = {}) {
    const own = String(label ?? '').trim();
    const name = String(person ?? '').trim();
    const role = personOnly ? '' : (own || String(kindLabel ?? '').trim());
    let text;
    if (!role) {
        text = personOnly ? (own || name) : name;
    } else if (!name) {
        text = role;
    } else {
        text = role.toLowerCase() === name.toLowerCase() ? name : `${role}: ${name}`;
    }
    return text && echo ? `${text} (echo)` : text;
}
