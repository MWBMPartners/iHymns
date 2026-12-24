<?php

declare(strict_types=1);

/**
 * settings_badges.php - the "where does this setting apply?" badges on the Settings page (#2300, plan phase W9)
 * ============================================================================================================
 *
 * ELI5
 * ----
 * Next to every setting on the Settings page there is a small label that says, in words, where the setting applies:
 * "This device only", "Follows your account" and so on. This file makes those labels, and it is the ONE place that
 * says what the words are. Where a setting has an entry in the shared settings list (profile_registry.php), the label
 * is worked out FROM that entry, so a setting can never say "This device only" while the list says it follows the
 * account.
 *
 * Detailed
 * --------
 *  - `settingsBadgeWords()` is the one table of words and icons. js/modules/settings-badges.js repeats the account
 *    wording for the signed-in case; tests/test-settings-badges.js compares the two (rule #35: a mechanism, not a
 *    comment).
 *  - `settingsRegistryBadge('appearance.theme')` reads the entry's `scope` from profileRegistryEntry(): `device` gives
 *    "This device only"; `account` and `shared` give the account wording. An id with no entry is a programming
 *    mistake and throws, so a typo cannot ship a badge that says nothing.
 *  - `settingsBadge($scope, $why)` is for a control that has NO registry entry. `$why` is a written reason (it is
 *    kept in a data attribute and the guard refuses an empty one). "This device only" is never the silent default.
 *  - The words printed here are what a visitor sees with no script, or while signed out: the account wording is the
 *    cautious one, "Follows you when you sign in and sync is on". settings-badges.js swaps in "Follows your account"
 *    once someone is signed in and sync is on. Nothing here is about a person: the page is a shared copy.
 *  - Colour is never the only signal: every badge has an icon (hidden from screen readers) and words, and a hidden
 *    "Applies to:" lead-in so a screen reader says what the words are for.
 *
 * @see includes/profile_registry.php              the shared settings list the badges come from
 * @see js/modules/settings-badges.js              swaps the wording for a signed-in person
 * @see tests/php/test-settings-page-badges.php    every control has a badge; every shared setting appears
 * @see tests/test-settings-badges.js              the PHP and JavaScript wording agree
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'profile_registry.php';

/**
 * The words, icon and style for each kind of badge.
 *
 *  - device          kept in this browser only
 *  - account         follows the person's account (text = signed out or sync off; textSignedIn = signed in, sync on)
 *  - account-action  a button or form that changes the account itself, not a preference
 *  - site            the same for everyone on this site (read-only facts and links)
 *
 * @return array<string, array{text: string, textSignedIn: string, icon: string}>
 */
function settingsBadgeWords(): array
{
    return [
        'device' => [
            'text'         => 'This device only',
            'textSignedIn' => 'This device only',
            'icon'         => 'fa-mobile-screen',
        ],
        'account' => [
            'text'         => 'Follows you when you sign in and sync is on',
            'textSignedIn' => 'Follows your account',
            'icon'         => 'fa-user',
        ],
        'account-action' => [
            'text'         => 'Changes your account',
            'textSignedIn' => 'Changes your account',
            'icon'         => 'fa-id-card',
        ],
        'site' => [
            'text'         => 'The same for everyone on this site',
            'textSignedIn' => 'The same for everyone on this site',
            'icon'         => 'fa-globe',
        ],
    ];
}

/**
 * Turn a registry scope (`device`, `account`, `shared`) into a badge kind.
 *
 * @param string $registryScope The `scope` field of a profile_registry.php entry.
 * @return string One of the keys of settingsBadgeWords().
 */
function settingsBadgeKindForRegistryScope(string $registryScope): string
{
    return $registryScope === 'device' ? 'device' : 'account';
}

/**
 * Make the badge HTML for a kind. Private helper: pages call the two functions below.
 *
 * @param string      $kind       A key of settingsBadgeWords().
 * @param string|null $registryId The registry id this badge was worked out from, or null.
 * @param string      $why        The written reason (for a badge with no registry entry), or ''.
 */
function settingsBadgeHtml(string $kind, ?string $registryId, string $why): string
{
    $words = settingsBadgeWords();
    if (!isset($words[$kind])) {
        throw new InvalidArgumentException('Unknown settings badge kind: ' . $kind);
    }
    $word = $words[$kind];
    $attrs = ' data-settings-badge data-badge-scope="' . htmlspecialchars($kind, ENT_QUOTES, 'UTF-8') . '"';
    if ($registryId !== null) {
        $attrs .= ' data-registry-id="' . htmlspecialchars($registryId, ENT_QUOTES, 'UTF-8') . '"';
    }
    if ($why !== '') {
        $attrs .= ' data-badge-reason="' . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . '"';
    }
    return '<span class="settings-badge settings-badge--' . htmlspecialchars($kind, ENT_QUOTES, 'UTF-8') . '"' . $attrs . '>'
        . '<i class="fa-solid ' . htmlspecialchars($word['icon'], ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i>'
        . '<span class="visually-hidden">Applies to: </span>'
        . '<span data-badge-text>' . htmlspecialchars($word['text'], ENT_QUOTES, 'UTF-8') . '</span>'
        . '</span>';
}

/**
 * The badge for a setting that has an entry in the shared settings list.
 *
 * @param string $registryId A registry id such as `appearance.theme`.
 * @return string Badge HTML (already escaped).
 * @throws InvalidArgumentException when the id has no entry.
 */
function settingsRegistryBadge(string $registryId): string
{
    $dot = strpos($registryId, '.');
    if ($dot === false) {
        throw new InvalidArgumentException('A registry id looks like section.key: ' . $registryId);
    }
    $entry = profileRegistryEntry(substr($registryId, 0, $dot), substr($registryId, $dot + 1));
    if ($entry === null) {
        throw new InvalidArgumentException('No profile registry entry for ' . $registryId);
    }
    return settingsBadgeHtml(settingsBadgeKindForRegistryScope((string)$entry['scope']), $registryId, '');
}

/**
 * The badge for a control with NO registry entry. A written reason is required.
 *
 * @param string $kind A key of settingsBadgeWords().
 * @param string $why  Why this control has no registry entry and why this kind is right (plain words).
 * @return string Badge HTML (already escaped).
 * @throws InvalidArgumentException when the reason is empty.
 */
function settingsBadge(string $kind, string $why): string
{
    if (trim($why) === '') {
        throw new InvalidArgumentException('A settings badge with no registry entry needs a written reason.');
    }
    return settingsBadgeHtml($kind, null, trim($why));
}
