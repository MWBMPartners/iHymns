<?php

declare(strict_types=1);

/**
 * iHymns - the Settings page: every control has a "where it applies" badge, nothing went missing (#2300, plan phase W9)
 * ====================================================================================================================
 *
 * ELI5
 * ----
 * Settings is one page with eleven sections. Next to every setting there must be a small label saying where it applies
 * ("This device only", "Follows your account" ...). This guard reads the real page and fails when:
 *   - a button, tick box, drop-down or text box is on the page with no label near it;
 *   - a setting in the shared settings list (the one rule #52 list, profile_registry.php entries that travel between
 *     sites) is nowhere on the page;
 *   - a label has no written reason where it has no entry in the shared list;
 *   - a control that was on the old page has gone (the rebuild only moves things);
 *   - the section links and the sections do not match, or a heading level is skipped.
 *
 * Detailed
 * --------
 * `settingsPageProblems($source)` is a pure function over the page source, so the mutation proofs at the bottom can
 * call it on damaged copies. It strips PHP after swapping each badge call for a marker, loads the rest into a DOM and
 * asks XPath. Nothing is a typed list of the page's controls (rule #34): the controls, the badges and the sections all
 * come from the markup. The ONE historical list is tests/fixtures/settings-page-ids.json, the ids and hooks of the old
 * page, because "what used to be here" cannot be derived from what is here.
 *
 * MUTATION PROOFS (run at the bottom of this file, every time): removing one badge, adding a bare button, removing a
 * required registry id, blanking a written reason, renaming a section, skipping a heading level and deleting an old
 * control id each turn the guard red.
 *
 *   php tests/php/test-settings-page-badges.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/settings_badges.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) {
        $fail++;
    }
}

/**
 * Every problem found in the Settings page source. An empty list means the page is fine.
 *
 * @param string $source        The text of includes/pages/settings.php.
 * @param array  $registry      The profile registry (profileRegistry()).
 * @param array  $oldPage       The decoded tests/fixtures/settings-page-ids.json.
 * @return list<string>
 */
function settingsPageProblems(string $source, array $registry, array $oldPage): array
{
    $problems = [];

    /* 1. The badge calls: pull out what they say, then swap each for a marker the DOM can see. */
    $registryIds = [];
    $reasons = [];
    $badgeRe = '/<\?=\s*(settingsRegistryBadge|settingsBadge)\(\s*(.*?)\)\s*\?>/s';
    $stripped = preg_replace_callback($badgeRe, static function (array $m) use (&$registryIds, &$reasons, &$problems): string {
        if ($m[1] === 'settingsRegistryBadge') {
            if (preg_match('/^\'([A-Za-z0-9]+\.[A-Za-z0-9]+)\'$/', trim($m[2]), $mm)) {
                $registryIds[] = $mm[1];
            } else {
                $problems[] = 'settingsRegistryBadge() must be given one quoted registry id: ' . trim($m[2]);
            }
        } elseif (preg_match('/^\'([a-z-]+)\'\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'$/s', trim($m[2]), $mm)) {
            $reasons[] = [$mm[1], trim($mm[2])];
        } else {
            $problems[] = 'settingsBadge() must be given a quoted kind and a quoted reason: ' . trim($m[2]);
        }
        return '<span data-settings-badge="1"></span>';
    }, $source);
    $stripped = preg_replace('/<\?php.*?\?>|<\?=.*?\?>/s', '', (string)$stripped);

    $words = settingsBadgeWords();
    foreach ($reasons as [$kind, $why]) {
        if (!isset($words[$kind])) {
            $problems[] = "unknown badge kind '$kind'";
        }
        if (strlen($why) < 12) {
            $problems[] = "a settingsBadge('$kind') has no real written reason";
        }
    }
    $byId = [];
    foreach ($registry as $entry) {
        $byId[$entry['id']] = $entry;
    }
    foreach (array_unique($registryIds) as $id) {
        if (!isset($byId[$id])) {
            $problems[] = "badge for '$id', which is not in the profile registry";
        }
    }

    /* 2. Every setting that travels between sites (rule #52 list = registry entries with cookie=true) is on the page. */
    foreach ($registry as $entry) {
        if (($entry['cookie'] ?? false) === true && !in_array($entry['id'], $registryIds, true)) {
            $problems[] = 'shared setting ' . $entry['id'] . ' has no item on the Settings page';
        }
    }

    /* 3. The DOM. */
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $stripped . '</body>');
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    $controls = $xp->query("//input[not(@type='hidden')] | //select | //textarea | //button | //a[contains(concat(' ', normalize-space(@class), ' '), ' btn ')]");
    foreach ($controls as $c) {
        /** @var DOMElement $c */
        $label = $c->getAttribute('id') !== '' ? '#' . $c->getAttribute('id') : '<' . $c->nodeName . ' ' . substr(trim($c->textContent), 0, 24) . '>';
        if ($xp->query('ancestor-or-self::*[string-length(@data-settings-exempt) > 11]', $c)->length > 0) {
            continue;
        }
        $items = $xp->query('ancestor::*[@data-settings-item]', $c);
        if ($items->length === 0) {
            $problems[] = "control $label is not inside a settings item";
            continue;
        }
        $hasBadge = false;
        foreach ($items as $it) {
            if ($xp->query('.//*[@data-settings-badge]', $it)->length > 0) {
                $hasBadge = true;
            }
        }
        if (!$hasBadge) {
            $problems[] = "control $label has no badge";
        }
    }
    foreach ($xp->query('//*[@data-settings-item]') as $it) {
        /** @var DOMElement $it */
        if ($xp->query('.//*[@data-settings-badge]', $it)->length === 0) {
            $problems[] = 'item ' . $it->getAttribute('data-settings-item') . ' has no badge';
        }
    }
    $itemNames = [];
    foreach ($xp->query('//*[@data-settings-item]') as $it) {
        $itemNames[] = $it->getAttribute('data-settings-item');
    }
    if (count($itemNames) !== count(array_unique($itemNames))) {
        $problems[] = 'two settings items share a name';
    }

    /* 4. Sections and the links to them. */
    $links = [];
    foreach ($xp->query('//*[@data-settings-jump]') as $a) {
        $links[] = $a->getAttribute('data-settings-jump');
    }
    $sections = [];
    foreach ($xp->query("//section[starts-with(@id, 'settings-') and contains(@class, 'settings-section')]") as $s) {
        /** @var DOMElement $s */
        $sid = substr($s->getAttribute('id'), strlen('settings-'));
        $sections[] = $sid;
        $labelled = $s->getAttribute('aria-labelledby');
        $h = $xp->query("./h2[@id='" . $labelled . "']", $s);
        if ($labelled === '' || $h->length !== 1) {
            $problems[] = "section $sid has no heading it is labelled by";
        }
    }
    if ($links !== $sections) {
        $problems[] = 'section links and sections differ: [' . implode(',', $links) . '] vs [' . implode(',', $sections) . ']';
    }
    foreach (['tab-profile', 'tab-app'] as $legacy) {
        if ($xp->query("//*[@id='$legacy']")->length !== 1) {
            $problems[] = "the old anchor #$legacy is gone";
        }
    }

    /* 5. Heading levels never jump down by more than one (h1 > h2 > h3 > h4). */
    $prev = 0;
    foreach ($xp->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6') as $h) {
        $level = (int)substr($h->nodeName, 1);
        if ($prev !== 0 && $level > $prev + 1) {
            $problems[] = 'heading level jumps from h' . $prev . ' to h' . $level . ': ' . substr(trim($h->textContent), 0, 30);
        }
        $prev = $level;
    }

    /* 6. Nothing that was reachable on the old page has gone. */
    foreach ($oldPage['ids'] as $id) {
        if ($xp->query("//*[@id='" . $id . "']")->length !== 1) {
            $problems[] = "the old control/hook #$id is missing or repeated";
        }
    }
    foreach ($oldPage['hooks'] as $hook) {
        if (strpos($source, $hook) === false) {
            $problems[] = "the old hook $hook is gone";
        }
    }
    return $problems;
}

$pageFile = $web . '/includes/pages/settings.php';
$source   = (string)file_get_contents($pageFile);
$old      = json_decode((string)file_get_contents($repo . '/tests/fixtures/settings-page-ids.json'), true);
$registry = profileRegistry();

echo "\n1 - the real page\n\n";
$problems = settingsPageProblems($source, $registry, $old);
chk('the Settings page has no problem', $problems === [], implode(' | ', array_slice($problems, 0, 6)));
chk('the page uses the badge helper file', strpos($source, "'settings_badges.php'") !== false);
chk('there are many items (the guard is not looking at nothing)', substr_count($source, 'data-settings-item=') >= 35, (string)substr_count($source, 'data-settings-item='));
chk('and many controls', preg_match_all('/<(input|select|textarea|button)\b/', $source) >= 60);

echo "\n2 - the words come from the registry\n\n";
$themeBadge  = settingsRegistryBadge('appearance.theme');
$midiBadge   = settingsRegistryBadge('device.midiPedal');
chk('an account-scope setting reads "Follows you when you sign in and sync is on" with no script', strpos($themeBadge, 'Follows you when you sign in and sync is on') !== false);
chk('a device-scope setting reads "This device only"', strpos($midiBadge, 'This device only') !== false && strpos($midiBadge, 'Follows') === false);
chk('every badge has an icon and words (colour is never the only signal)', strpos($themeBadge, '<i class="fa-solid') !== false && strpos($themeBadge, 'data-badge-text') !== false);
chk('a screen reader is told what the words are for', strpos($themeBadge, 'Applies to: ') !== false);
$threw = false;
try { settingsRegistryBadge('appearance.nonsense'); } catch (InvalidArgumentException $e) { $threw = true; }
chk('an id with no registry entry throws', $threw);
$threw = false;
try { settingsBadge('device', '   '); } catch (InvalidArgumentException $e) { $threw = true; }
chk('a badge with no written reason throws', $threw);
foreach ($registry as $e) {
    if (($e['scope'] ?? '') === 'device') {
        chk('device entry ' . $e['id'] . ' makes a "This device only" badge', strpos(settingsRegistryBadge($e['id']), 'This device only') !== false);
    }
}

echo "\n3 - mutation proofs (each damage must turn the guard red)\n\n";
$mut = static function (string $label, callable $damage, string $expect) use ($source, $registry, $old): void {
    $copy = $damage($source);
    $found = settingsPageProblems($copy, $registry, $old);
    $hit = false;
    foreach ($found as $p) {
        if (strpos($p, $expect) !== false) {
            $hit = true;
        }
    }
    chk('mutation: ' . $label, $copy !== $source && $hit, $copy === $source ? 'the damage changed nothing' : implode(' | ', array_slice($found, 0, 3)));
};
$mut('remove one registry badge', static fn(string $s): string => str_replace("<?= settingsRegistryBadge('appearance.cvd') ?>", '', $s), 'appearance.cvd');
$mut('remove a device badge', static fn(string $s): string => str_replace("<?= settingsRegistryBadge('device.midiPedal') ?>", '', $s), 'midi');
$mut('add a bare button', static fn(string $s): string => str_replace('<div id="settings-content" tabindex="-1">', '<div id="settings-content" tabindex="-1"><button type="button" id="stray-btn">x</button>', $s), 'stray-btn');
$mut('add a bare tick box inside a section but outside any item', static fn(string $s): string => str_replace('<h2 class="h5 settings-section-title" id="settings-sync-title" tabindex="-1">', '<input type="checkbox" id="stray-box"><h2 class="h5 settings-section-title" id="settings-sync-title" tabindex="-1">', $s), 'stray-box');
$mut('a shared setting left off the page', static fn(string $s): string => str_replace("settingsRegistryBadge('appearance.theme')", "settingsRegistryBadge('appearance.cvd')", $s), 'appearance.theme');
$mut('blank a written reason', static fn(string $s): string => preg_replace("/settingsBadge\\('device', '[^']*'\\)/", "settingsBadge('device', '')", $s, 1), 'no real written reason');
$mut('a badge for an id the registry does not have', static fn(string $s): string => str_replace("settingsRegistryBadge('appearance.cvd')", "settingsRegistryBadge('appearance.nope')", $s), 'appearance.nope');
$mut('rename a section so the jump link misses', static fn(string $s): string => str_replace('id="settings-sync" aria-labelledby', 'id="settings-syncc" aria-labelledby', $s), 'section links and sections differ');
$mut('skip a heading level', static fn(string $s): string => str_replace('<h2 class="h5 settings-section-title" id="settings-sync-title" tabindex="-1">', '<h5>skipped</h5><h2 class="h5 settings-section-title" id="settings-sync-title" tabindex="-1">', $s), 'heading level jumps');
$mut('delete an old control id', static fn(string $s): string => str_replace('id="reset-settings-btn"', 'id="reset-settings-btn-x"', $s), 'reset-settings-btn');
$mut('drop the old #tab-profile anchor', static fn(string $s): string => str_replace('id="tab-profile"', 'id="tab-profile-x"', $s), 'tab-profile');
$mut('an item with no badge', static fn(string $s): string => str_replace("<?= settingsRegistryBadge('search.numpadLiveSearch') ?>", '', $s), 'numpadLiveSearch');

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
