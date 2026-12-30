/**
 * settings-sections.js - jumping between the sections of the Settings page (#2300, plan phase W9)
 * ==============================================================================================
 *
 * ELI5
 * ----
 * Settings is one long page with twelve sections and a row of links at the top. A link scrolls to its section and
 * moves the keyboard focus to the section's heading, so a keyboard or screen-reader user lands where they clicked.
 * Older links that point at "#tab-profile" or "#tab-app" (the two tabs the page used to have) still land in the right
 * section.
 *
 * Detailed
 * --------
 *  - PURE half: `sectionForHash()` turns a URL hash into a section id (or null). `LEGACY_HASHES` is the one table of
 *    the two old tab names; the links in index.php, home.php, manage/index.php and admin-nav.php use them, and
 *    tests/test-settings-sections.js finds those links in the tree and checks each one still lands (rule #33: a URL
 *    another page emits is a contract).
 *  - PAGE half: `bindSettingsJumpNav()` wires the links; `jumpToSection()` scrolls and focuses. Scrolling is never
 *    animated (no smooth scroll), so Reduce Motion is respected without having to ask for it.
 *  - Without script the links still work: they are plain `#settings-...` anchors.
 *
 * @module modules/settings-sections
 */

/** The section ids, in page order. Must match the `id="settings-<id>"` sections in includes/pages/settings.php. */
export const SECTION_IDS = Object.freeze([
    'account', 'security', 'sync', 'appearance', 'reading', 'search', 'offline', 'exporting', 'notifications', 'privacy', 'data', 'about',
]);

/** The two old tab names, and the section each now lands in. */
export const LEGACY_HASHES = Object.freeze({
    '#tab-profile': 'account',
    '#tab-app': 'appearance',
});

/**
 * Which section does a URL hash point at?
 *
 * @param {string} hash e.g. "#tab-profile" or "#settings-sync" (case does not matter)
 * @returns {string|null} a section id, or null when the hash names none.
 */
export function sectionForHash(hash) {
    const h = String(hash || '').trim().toLowerCase();
    if (Object.prototype.hasOwnProperty.call(LEGACY_HASHES, h)) return LEGACY_HASHES[h];
    const m = /^#settings-([a-z]+)$/.exec(h);
    return m && SECTION_IDS.includes(m[1]) ? m[1] : null;
}

/**
 * Scroll a section into view and put the keyboard focus on its heading.
 *
 * @param {Document|ParentNode} root
 * @param {string} id A section id.
 * @returns {boolean} true when the section was found.
 */
export function jumpToSection(root, id) {
    const section = root.querySelector('#settings-' + CSS.escape(id));
    if (!section) return false;
    const heading = section.querySelector('.settings-section-title');
    section.scrollIntoView({ block: 'start' });
    if (heading) heading.focus({ preventScroll: true });
    return true;
}

/**
 * Make the jump links scroll and focus instead of leaving the page.
 *
 * @param {Document|ParentNode} root
 * @returns {number} how many links were wired.
 */
export function bindSettingsJumpNav(root) {
    let n = 0;
    root.querySelectorAll('[data-settings-jump]').forEach((link) => {
        if (link.dataset.settingsJumpBound === '1') return;
        link.dataset.settingsJumpBound = '1';
        link.addEventListener('click', (e) => {
            const id = link.getAttribute('data-settings-jump');
            if (jumpToSection(root, id)) {
                e.preventDefault();
                try { history.replaceState(history.state, '', '#settings-' + id); } catch { /* the address bar is optional */ }
            }
        });
        n++;
    });
    return n;
}
