/**
 * settings-badges.js - the "where does this setting apply?" words on the Settings page (#2300, plan phase W9)
 * ==========================================================================================================
 *
 * ELI5
 * ----
 * Next to every setting there is a small label: "This device only", "Follows your account", and so on. The server
 * prints the label with the cautious words (the ones that are true when nobody is signed in). This file changes the
 * "follows" label to the plain "Follows your account" once a person is signed in AND saving settings to the account
 * is switched on. Signed out, or with sync off, it says "Follows you when you sign in and sync is on".
 *
 * Detailed
 * --------
 *  - PURE half: `badgeText()` and `BADGE_WORDS`. They read nothing from the page. The words are the ones in
 *    includes/settings_badges.php (`settingsBadgeWords()`); tests/test-settings-badges.js compares the two so they
 *    cannot drift (rule #35).
 *  - PAGE half: `refreshSettingsBadges()` finds every `[data-settings-badge]` and sets its `[data-badge-text]`. It
 *    never changes an element's size class or colour: the words are the signal, the colour is only decoration.
 *  - Nothing personal is written into the HTML: the page is a shared copy. The only state read is "signed in" and
 *    "sync on", both passed in by the caller.
 *
 * @module modules/settings-badges
 */

/** The words for each badge kind. `signedOut` is what the server prints; `signedIn` replaces it when sync is on. */
export const BADGE_WORDS = Object.freeze({
    'device':         Object.freeze({ signedOut: 'This device only',                           signedIn: 'This device only' }),
    'account':        Object.freeze({ signedOut: 'Follows you when you sign in and sync is on', signedIn: 'Follows your account' }),
    'account-action': Object.freeze({ signedOut: 'Changes your account',                       signedIn: 'Changes your account' }),
    'site':           Object.freeze({ signedOut: 'The same for everyone on this site',         signedIn: 'The same for everyone on this site' }),
});

/**
 * The words for one badge.
 *
 * @param {string} kind  A key of BADGE_WORDS. An unknown kind gets the cautious "This device only" never; it returns ''.
 * @param {{signedIn?: boolean, syncOn?: boolean}} state Both must be exactly true for the signed-in wording.
 * @returns {string}
 */
export function badgeText(kind, state = {}) {
    const words = BADGE_WORDS[kind];
    if (!words) return '';
    return state.signedIn === true && state.syncOn === true ? words.signedIn : words.signedOut;
}

/**
 * Put the right words in every badge under `root`.
 *
 * @param {ParentNode} root
 * @param {{signedIn?: boolean, syncOn?: boolean}} state
 * @returns {number} How many badges were updated.
 */
export function refreshSettingsBadges(root, state) {
    let n = 0;
    root.querySelectorAll('[data-settings-badge]').forEach((badge) => {
        const text = badgeText(badge.getAttribute('data-badge-scope') || '', state);
        const slot = badge.querySelector('[data-badge-text]');
        if (text && slot && slot.textContent !== text) {
            slot.textContent = text;
            n++;
        }
    });
    return n;
}
