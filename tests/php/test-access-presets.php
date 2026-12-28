<?php

declare(strict_types=1);

/**
 * iHymns - the ready-made access choices, with preview and Undo (#2419, D-132)
 * ============================================================================
 *
 * ELI5: three ready-made choices ("Open", "Public domain for visitors", "Licensed and by level")
 * set two things per site: content locking and the public-domain rule. This file proves the
 * choices, the preview, the safety rules and Undo.
 *
 * Part 1 (no database; always runs) - derived from the tree and from the pure planner:
 *   - the page card, the API twin and the page's POST handler all go through includes/access_presets.php
 *     and none of them writes the two settings themselves (rules #22, #35, #48);
 *   - the API twin's gate is the SAME entitlement as the page (rule #1587);
 *   - the planner's truth table: classification, what changes, and what stays untouched.
 * Part 2 (needs IHYMNS_TEST_DSN; otherwise SKIP = NOT RUN) - a real database copy: preview writes
 *   nothing; apply writes exactly the plan; switching ON needs the typed word and the readiness
 *   checks; switching OFF never does; Undo restores the exact earlier values, once, and refuses
 *   when someone changed the settings since.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-access-presets.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripC(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
            $out .= $t[1];
        } else { $out .= $t; }
    }
    return $out;
}

$coreSrc = stripC((string)file_get_contents($web . '/includes/access_presets.php'));
$cardSrc = stripC((string)file_get_contents($web . '/manage/includes/access-presets-card.php'));
$pageSrc = stripC((string)file_get_contents($web . '/manage/gating.php'));
$apiSrc  = stripC((string)file_get_contents($web . '/api.php'));
$linksSrc = (string)file_get_contents($web . '/manage/includes/admin-links.php');

echo "Part 1: wiring and the planner\n";

/* The twin's block, cut from the real source (never a typed copy). */
$apiStart = strpos($apiSrc, "case 'access_preset_overview':");
$apiEnd   = $apiStart === false ? false : strpos($apiSrc, "case 'admin_groups':", $apiStart);
$apiBlock = $apiStart === false || $apiEnd === false ? '' : substr($apiSrc, $apiStart, $apiEnd - $apiStart);
chk('the API twin handles all four actions', $apiBlock !== ''
    && str_contains($apiBlock, "case 'access_preset_preview':")
    && str_contains($apiBlock, "case 'access_preset_apply':")
    && str_contains($apiBlock, "case 'access_preset_undo':"));
chk('the API twin gates on manage_configuration, the same as the page', str_contains($apiBlock, "userHasEntitlement('manage_configuration'") && str_contains($pageSrc, "userHasEntitlement('manage_configuration'"));
chk('the API twin calls the shared core for every action', preg_match_all('/accessPreset(Overview|Preview|Apply|Undo)\(/', $apiBlock) >= 4);
chk('the API twin checks same-origin for cookie writes and skips it only for an Authorization header', str_contains($apiBlock, 'validateCsrfRequest(null)') && str_contains($apiBlock, 'apiTokenBearerHeaderValue()'));
chk('the API twin answers a reason word with the status (rule #35)', str_contains($apiBlock, "'reason' =>"));

$pageStart = strpos($pageSrc, "in_array(\$postAction, ['access_preset_apply', 'access_preset_undo']");
$pageBlock = $pageStart === false ? '' : substr($pageSrc, $pageStart, 3200);
chk('the page handler calls the shared core and checks CSRF first', $pageBlock !== ''
    && strpos($pageBlock, 'validateCsrfRequest(') < strpos($pageBlock, 'accessPresetApply(')
    && str_contains($pageBlock, 'accessPresetUndo('));

/* Nobody but the two single writers may write the two settings; the presets core never does it itself. */
chk('the core writes the settings only through the two single writers', str_contains($coreSrc, 'contentLockSetSites(') && str_contains($coreSrc, 'pdScopeSetSites(')
    && !preg_match('/setAppSetting\s*\(\s*\$\w+\s*,\s*[\'"](content_gating_|pd_scope_)/', $coreSrc));
chk('the card and the page handler never write the settings themselves', !preg_match('/setAppSetting|saveSetting|contentLockSetSites|pdScopeSetSites/', $cardSrc . $pageBlock));
chk('the Undo record is the only other thing the core stores', preg_match_all('/setAppSetting\s*\(/', $coreSrc) === 2);

/* Every preset key the page mentions exists in the one map; the card draws from the map, not a typed list. */
require_once $web . '/includes/environment.php';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['HTTP_HOST'] = 'example.test';
require_once $web . '/includes/access_presets.php';
chk('the card draws the choices from the core (no typed list of choices)', str_contains($cardSrc, 'accessPresetOverview()') && !preg_match("/['\"](open|public_domain|licensed)['\"]/", $cardSrc));
chk('there are exactly three ready-made choices', array_keys(ACCESS_PRESETS) === ['open', 'public_domain', 'licensed']);

/* the planner: classification */
chk('classify: off/off = open', accessPresetClassify(false, false) === 'open');
chk('classify: off/on = public domain', accessPresetClassify(false, true) === 'public_domain');
chk('classify: on/on = licensed', accessPresetClassify(true, true) === 'licensed');
chk('classify: on/off = custom (a real state, not a ready-made one)', accessPresetClassify(true, false) === 'custom');

$none = accessPresetStateFromLists([], []);
chk('state: nothing set is Open on every site', array_unique(array_column($none, 'preset')) === ['open'] && count($none) === 3);

$p = accessPresetPlan($none, 'licensed', ['alpha']);
chk('plan: Licensed on alpha only changes two settings, on alpha only', $p !== null && $p['changeCount'] === 2 && count($p['rows']) === 1 && $p['rows'][0]['site'] === 'alpha');
chk('plan: it says it turns protection on', $p !== null && $p['turnsOn'] && $p['turnsLockOn'] && $p['turnsPdOn']);
$p = accessPresetPlan(accessPresetStateFromLists(['alpha'], ['alpha']), 'licensed', ['alpha']);
chk('plan: choosing what is already set changes nothing', $p !== null && $p['noChange'] && $p['changeCount'] === 0 && !$p['turnsOn']);
$p = accessPresetPlan(accessPresetStateFromLists(['alpha', 'beta'], ['alpha', 'beta']), 'open', ['alpha', 'beta', 'production']);
chk('plan: Open only switches things off and needs no confirmation', $p !== null && $p['changeCount'] === 4 && !$p['turnsOn']);
$p = accessPresetPlan($none, 'public_domain', ['beta']);
chk('plan: Public domain turns only the rule on, not locking', $p !== null && $p['changeCount'] === 1 && $p['turnsPdOn'] && !$p['turnsLockOn']);
chk('plan: an unknown choice, or no site, gives no plan', accessPresetPlan($none, 'nope', ['alpha']) === null && accessPresetPlan($none, 'open', []) === null && accessPresetPlan($none, 'open', ['mars']) === null);

$after = accessPresetListsAfter(['alpha', 'production'], ['production'], 'public_domain', ['alpha', 'beta']);
chk('lists after: sites not picked keep what they had; picked sites follow the choice', $after === ['lock' => ['production'], 'pd' => ['alpha', 'beta', 'production']]);

echo "\nPart 2: real rows\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2419_presets';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;
require_once $web . '/includes/db_mysql.php';
$GLOBALS['_mysqliConnection'] = $db;

function rawGet(\mysqli $db, string $k): ?string
{
    $r = $db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = '$k'")->fetch_row();
    return $r === null ? null : (string)$r[0];
}
function snapshot(\mysqli $db): string
{
    return json_encode([rawGet($db, 'content_gating_channels'), rawGet($db, 'content_gating_enabled'), rawGet($db, 'pd_scope_channels'), rawGet($db, 'access_preset_undo')]);
}
function allSettings(\mysqli $db): string
{
    $rows = $db->query('SELECT SettingKey, SettingValue FROM tblAppSettings ORDER BY SettingKey')->fetch_all(MYSQLI_NUM);
    return md5(json_encode($rows));
}

/* a fresh install: open everywhere. Make the wizard's "ready" checks pass (schema.sql has the tables). */
chk('a fresh install is Open on every site', array_unique(array_column(accessPresetStateNow(), 'preset')) === ['open']);

$before = allSettings($db);
$pv = accessPresetPreview($db, 'licensed', ['alpha']);
chk('preview answers, says confirmation is needed, and lists the checks', $pv['ok'] && $pv['needsConfirm'] === true && $pv['confirmWord'] === 'ENFORCE' && is_array($pv['readiness']));
chk('preview writes NOTHING', allSettings($db) === $before);
$pvOff = accessPresetPreview($db, 'open', ['alpha']);
chk('preview of "nothing to change" is fine and needs no confirmation', $pvOff['ok'] && $pvOff['plan']['noChange'] && $pvOff['needsConfirm'] === false);
chk('preview of a bad choice refuses with a reason word', accessPresetPreview($db, 'nope', ['alpha'])['reason'] === 'unknown_preset' && accessPresetPreview($db, 'open', [])['reason'] === 'no_sites');

/* apply without the word is refused and writes nothing */
$r = accessPresetApply($db, 'public_domain', ['alpha'], 7, '', false);
chk('switching the rule on without the word is refused (409 confirm_required)', !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'confirm_required');
chk('...and nothing was written (not even an Undo record)', allSettings($db) === $before);
$r = accessPresetApply($db, 'public_domain', ['alpha'], 7, 'enforce', false);
chk('the word must be typed exactly (lower case is refused)', !$r['ok'] && $r['reason'] === 'confirm_required');

/* Public domain on alpha */
$r = accessPresetApply($db, 'public_domain', ['alpha'], 7, 'ENFORCE', false);
chk('Public domain on alpha is applied', $r['ok'] && $r['changed'] === true && $r['undoAvailable'] === true);
chk('...the rule is ticked on alpha only, locking untouched', rawGet($db, 'pd_scope_channels') === 'alpha' && rawGet($db, 'content_gating_channels') === 'none' && rawGet($db, 'content_gating_enabled') === '0');
chk('...the state read back says so', array_column(accessPresetStateNow(), 'preset', 'site') === ['alpha' => 'public_domain', 'beta' => 'open', 'production' => 'open']);
$undoRec = json_decode((string)rawGet($db, 'access_preset_undo'), true);
chk('...the Undo record keeps what it was, who did it and what it set', $undoRec['before'] === ['lock' => [], 'pd' => []] && $undoRec['after'] === ['lock' => [], 'pd' => ['alpha']] && $undoRec['by'] === 7);

/* Undo */
$r = accessPresetUndo($db, 7);
chk('Undo puts the earlier settings back exactly', $r['ok'] && rawGet($db, 'pd_scope_channels') === 'none' && array_unique(array_column(accessPresetStateNow(), 'preset')) === ['open']);
chk('...and the record is cleared, so a second Undo has nothing to do (404 nothing_to_undo)', ($r2 = accessPresetUndo($db, 7))['status'] === 404 && $r2['reason'] === 'nothing_to_undo');

/* Licensed: needs the readiness checks too. The fresh database has the tables; warnings need acknowledging. */
$r = accessPresetApply($db, 'licensed', ['beta'], 7, 'ENFORCE', false);
if (!$r['ok']) {
    chk('Licensed without acknowledging the readiness warnings is refused, nothing written', $r['status'] === 409 && $r['reason'] === 'warnings_unacknowledged' && rawGet($db, 'content_gating_channels') === 'none');
    $r = accessPresetApply($db, 'licensed', ['beta'], 7, 'ENFORCE', true);
} else {
    chk('Licensed applied without warnings to acknowledge (this database has none)', true);
}
chk('Licensed on beta is applied once the warnings are acknowledged', $r['ok'] && $r['changed']);
chk('...locking and the rule are on for beta only, and the old single value stays OFF (not all three)', rawGet($db, 'content_gating_channels') === 'beta' && rawGet($db, 'pd_scope_channels') === 'beta' && rawGet($db, 'content_gating_enabled') === '0');

/* a later change blocks Undo (never overwrite a newer change) */
pdScopeSetSites($db, ['beta', 'production']);
$r = accessPresetUndo($db, 7);
chk('Undo refuses when the settings were changed since (409 changed_since) and changes nothing', !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'changed_since' && rawGet($db, 'pd_scope_channels') === 'beta,production');
chk('...and the overview says Undo is no longer current', accessPresetOverview()['undo']['stillCurrent'] === false);

/* Open never needs a check, even right after something went ON on several sites */
$r = accessPresetApply($db, 'open', CONTENT_LOCK_ALL_SITES, 7, '', false);
chk('Open (everything off) needs no word and no checks, on all sites at once', $r['ok'] && $r['changed'] && rawGet($db, 'content_gating_channels') === 'none' && rawGet($db, 'pd_scope_channels') === 'none');
chk('...and Undo of that brings back the earlier state', accessPresetUndo($db, 7)['ok'] && rawGet($db, 'content_gating_channels') === 'beta' && rawGet($db, 'pd_scope_channels') === 'beta,production');

/* choosing what is already set is a no-op that keeps the existing Undo */
chk('choosing what is already set changes nothing', ($r = accessPresetApply($db, 'open', ['alpha'], 7, '', false))['ok'] && $r['changed'] === false);

/* a missing switch table: tables absent = refused as not_ready, never half-applied */
$db->query('RENAME TABLE tblAccessTiers TO tblAccessTiersX');
$snapBefore = snapshot($db);
$r = accessPresetApply($db, 'licensed', ['production'], 7, 'ENFORCE', true);
$db->query('RENAME TABLE tblAccessTiersX TO tblAccessTiers');
chk('locking is refused as not_ready when the membership level table is missing, nothing written', !$r['ok'] && $r['reason'] === 'not_ready' && $snapBefore === snapshot($db), (string)($r['reason'] ?? ''));

$db->query("DROP DATABASE `{$name}`");
echo $fail === 0 ? "\nOK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
