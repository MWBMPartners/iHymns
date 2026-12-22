<?php

declare(strict_types=1);

/**
 * tests/php/test-editor-autosave-setting.php — the editor auto-save setting (#2287, D-024)
 *
 * ELI5: editors save only when someone presses Save, unless an admin switches
 * auto-save on for a site. This test makes sure it really is OFF by default,
 * that the wait is always between 10 and 120 seconds, that the two setting
 * names are written in exactly one file, that the admin card and its save
 * action are built on those names and only accept the three real channels, and
 * that every admin page gets the policy note from the footer.
 *
 * Covers (all derived from the tree, rule #34):
 *   1. editorAutosaveDelayClamp() truth table.
 *   2. Defaults: key names, 'none', 10/120/15; JS copy of the numbers agrees (rule #35).
 *   3. editorSavePolicy() with no database row fails closed (off, 15).
 *   4. Each quoted settings key appears in exactly one file under appWeb/.
 *   5. configuration.php handler: constants not retyped keys, three channels only,
 *      'none' for empty, clamp used, gated by entitlement + CSRF, card posts the action,
 *      number input bounds come from the constants.
 *   6. admin-footer.php emits the JSON element from editorSavePolicy().
 *   7. API-coverage guard maps save_editor_autosave as web-only.
 *
 * Mutation-proven (rule #34): default 'none' -> 'production' (2, 3 fail);
 * retype the key in configuration.php (4 fails); drop the channel check
 * (5 fails); remove the footer element (6 fails); change 120 in save-policy.js (2 fails).
 *
 *   php tests/php/test-editor-autosave-setting.php
 */

$repo    = dirname(__DIR__, 2);
$web     = $repo . '/appWeb/public_html';
$core    = $web . '/includes/editor_save_policy.php';
$conf    = $web . '/manage/configuration.php';
$footer  = $web . '/manage/includes/admin-footer.php';
$jsFile  = $web . '/js/modules/save-policy.js';
$covFile = $repo . '/tests/php/test-manage-action-api-coverage.php';

$passed = 0;
$failed = 0;
function ea(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: {$label}\n"; }
    else { $failed++; fwrite(STDERR, "FAIL: {$label}\n"); }
}
function eaStrip(string $php): string
{
    $out = '';
    foreach (token_get_all($php) as $tok) {
        if (is_array($tok)) {
            $out .= ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) ? preg_replace('/[^\n]/', ' ', $tok[1]) : $tok[1];
        } else { $out .= $tok; }
    }
    return $out;
}
foreach ([$core, $conf, $footer, $jsFile, $covFile] as $f) {
    if (!file_exists($f)) { fwrite(STDERR, "FAIL: required file missing: {$f}\n"); exit(1); }
}
require_once $core;

echo "1. editorAutosaveDelayClamp()\n";
ea('null, empty and junk give 15', editorAutosaveDelayClamp(null) === 15 && editorAutosaveDelayClamp('') === 15 && editorAutosaveDelayClamp('abc') === 15 && editorAutosaveDelayClamp('12.5') === 15 && editorAutosaveDelayClamp('1e3') === 15);
ea('below 10 is pulled up to 10', editorAutosaveDelayClamp('0') === 10 && editorAutosaveDelayClamp('-5') === 10 && editorAutosaveDelayClamp('9') === 10);
ea('above 120 is pulled down to 120', editorAutosaveDelayClamp('121') === 120 && editorAutosaveDelayClamp('99999') === 120);
ea('in-range values pass through (with spaces)', editorAutosaveDelayClamp('10') === 10 && editorAutosaveDelayClamp(' 45 ') === 45 && editorAutosaveDelayClamp('120') === 120);

echo "2. Defaults and the JS copy\n";
ea('stored keys are the expected names', EDITOR_AUTOSAVE_SETTING_KEY === 'editor_autosave_channels' && EDITOR_AUTOSAVE_DELAY_KEY === 'editor_autosave_delay_seconds');
ea('default is "none" (off)', EDITOR_AUTOSAVE_DEFAULT === 'none');
ea('bounds are 10, 120, default 15', EDITOR_AUTOSAVE_DELAY_MIN === 10 && EDITOR_AUTOSAVE_DELAY_MAX === 120 && EDITOR_AUTOSAVE_DELAY_DEFAULT === 15);
$js = (string)file_get_contents($jsFile);
ea('save-policy.js repeats the same three numbers',
    (bool)preg_match('/AUTOSAVE_DELAY_MIN_SECONDS\s*=\s*' . EDITOR_AUTOSAVE_DELAY_MIN . '\b/', $js)
    && (bool)preg_match('/AUTOSAVE_DELAY_MAX_SECONDS\s*=\s*' . EDITOR_AUTOSAVE_DELAY_MAX . '\b/', $js)
    && (bool)preg_match('/AUTOSAVE_DELAY_DEFAULT_SECONDS\s*=\s*' . EDITOR_AUTOSAVE_DELAY_DEFAULT . '\b/', $js));

echo "3. Fails closed\n";
$p = editorSavePolicy();
ea('with no stored value (no database here) auto-save is OFF and the wait is 15', $p['autoSave'] === false && $p['delaySeconds'] === 15);

echo "4. Each key is written once\n";
$files = array_filter(explode("\0", (string)shell_exec('git -C ' . escapeshellarg($repo) . ' ls-files -z --cached --others --exclude-standard -- appWeb')));
foreach (['editor_autosave_channels', 'editor_autosave_delay_seconds'] as $key) {
    $holders = [];
    foreach ($files as $rel) {
        if (!preg_match('/\.(php|js|html)$/', $rel) || str_contains($rel, 'private_html/lib/')) { continue; }
        if (preg_match('/[\'"]' . preg_quote($key, '/') . '[\'"]/', (string)@file_get_contents($repo . '/' . $rel))) { $holders[] = $rel; }
    }
    ea("the quoted key {$key} appears in exactly one file (" . implode(', ', $holders) . ')', $holders === ['appWeb/public_html/includes/editor_save_policy.php']);
}

echo "5. The admin handler and card\n";
$c = eaStrip((string)file_get_contents($conf));
$h = strpos($c, "\$action === 'save_editor_autosave'");
ea('configuration.php has a save_editor_autosave handler', $h !== false);
$hb = $h === false ? '' : substr($c, $h, 2800);
ea('it saves through both constants', str_contains($hb, 'EDITOR_AUTOSAVE_SETTING_KEY') && str_contains($hb, 'EDITOR_AUTOSAVE_DELAY_KEY'));
ea('it only accepts the three real channels', (bool)preg_match('/\$validAsChans\s*=\s*\[\s*[\'"]alpha[\'"]\s*,\s*[\'"]beta[\'"]\s*,\s*[\'"]production[\'"]\s*\]/', $hb) && str_contains($hb, 'in_array($c, $validAsChans, true)'));
ea('an empty tick-set stores "none", never an empty string', (bool)preg_match('/\$asChansOut\s*===\s*\[\]\s*\?\s*[\'"]none[\'"]/', $hb));
ea('the wait goes through editorAutosaveDelayClamp()', str_contains($hb, 'editorAutosaveDelayClamp('));
ea('the page is gated by manage_configuration before any action', (bool)preg_match('/userHasEntitlement\(\s*[\'"]manage_configuration[\'"]/', $c) && strpos($c, "userHasEntitlement('manage_configuration'") < $h);
ea('the page checks CSRF before running the classic actions', (bool)preg_match('/validateCsrf(Request)?\(/', substr($c, 0, $h)));
ea('the card posts to the same action', str_contains($c, 'value="save_editor_autosave"'));
ea('the number input takes its bounds from the constants', str_contains($c, 'min="<?= EDITOR_AUTOSAVE_DELAY_MIN ?>"') && str_contains($c, 'max="<?= EDITOR_AUTOSAVE_DELAY_MAX ?>"'));

echo "6. The footer note\n";
$f = eaStrip((string)file_get_contents($footer));
ea('admin-footer.php emits id="ihymns-save-policy" as application/json', str_contains($f, 'type="application/json" id="ihymns-save-policy"'));
ea('its content comes from editorSavePolicy() with the safe JSON flags', str_contains($f, 'editorSavePolicy()') && str_contains($f, 'JSON_HEX_TAG') && str_contains($f, 'JSON_HEX_AMP'));
ea('the element id matches save-policy.js', str_contains($js, "'ihymns-save-policy'"));

echo "7. API coverage mapping\n";
ea('the coverage guard maps save_editor_autosave as web-only', (bool)preg_match('/[\'"]save_editor_autosave[\'"]\s*=>\s*[\'"]web_only:/', (string)file_get_contents($covFile)));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
