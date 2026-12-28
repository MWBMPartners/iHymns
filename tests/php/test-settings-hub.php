<?php

declare(strict_types=1);

/**
 * iHymns — Settings hub guard (#2419, D-133)
 *
 * ELI5: the Settings page is now a front page plus short topic pages. This
 * proves, from the files themselves, that (1) every block on the page sits in
 * exactly one topic, (2) every save form lives inside a block that is in a
 * topic and every save the page handles still has its form, (3) the hub draws
 * every topic, (4) every old "#anchor" link anywhere in the tree still lands
 * in a topic, (5) the search finds each block by its own name and never reads
 * stored settings (so a secret cannot appear), and (6) the permission, CSRF
 * and json-reply plumbing of the page was not touched. Lists are derived from
 * the tree, never typed here.
 *
 * Usage: php tests/php/test-settings-hub.php   (exit 0 = pass)
 */

$root   = dirname(__DIR__, 2);
$manage = $root . '/appWeb/public_html/manage';
$fail   = [];
$checks = 0;
$ok = static function (bool $cond, string $msg) use (&$fail, &$checks): void {
    $checks++;
    if (!$cond) { $fail[] = $msg; }
};
$stripC = static fn(string $s): string => preg_replace('~/\*(?!\s*/?settings-card).*?\*/~s', '', $s) ?? $s;

$pageSrc = (string)file_get_contents($manage . '/configuration.php');
$hubSrc  = (string)file_get_contents($manage . '/includes/settings-hub.php');
require_once $manage . '/includes/settings-hub.php';

/* ---- (1) blocks on the page, derived from the page ------------------------ */
preg_match_all("~<\?php if \(settingsHubShow\('([a-z0-9-]+)'\)\): /\* settings-card:([a-z0-9-]+) \*/ \?>~", $pageSrc, $om, PREG_SET_ORDER);
preg_match_all("~<\?php endif; /\* /settings-card:([a-z0-9-]+) \*/ \?>~", $pageSrc, $cm);
$openKeys  = array_column($om, 1);
$closeKeys = $cm[1];
foreach ($om as $r) { $ok($r[1] === $r[2], "marker key mismatch: {$r[1]} vs {$r[2]}"); }
$ok($openKeys === $closeKeys, 'every block must open and close in the same order with the same key');
$ok(count($openKeys) === count(array_unique($openKeys)), 'a block key is used twice on the page');
$ok(count($openKeys) >= 20, 'found only ' . count($openKeys) . ' blocks - the marker pattern is stale');

/* every card drawn on the page must be inside a block marker */
$cardCount = preg_match_all('~<div class="card bg-body-tertiary border-secondary mb-4"~', $pageSrc);
$ok($cardCount === count($openKeys), "the page draws $cardCount cards but only " . count($openKeys) . ' are inside a topic block');

/* split the page into blocks (key => source) */
$blocks = [];
foreach ($openKeys as $k) {
    $a = strpos($pageSrc, "settings-card:$k */ ?>");
    $b = strpos($pageSrc, "/settings-card:$k */ ?>");
    $blocks[$k] = ($a !== false && $b !== false && $b > $a) ? substr($pageSrc, $a, $b - $a) : '';
    $ok($blocks[$k] !== '', "block '$k' has no body");
}

/* registry */
$registryCards = [];
foreach (SETTINGS_HUB_TOPICS as $tk => $topic) {
    $ok($topic['cards'] !== [], "topic '$tk' is empty");
    $ok(str_starts_with($topic['icon'], 'bi-'), "topic '$tk' icon is not a bootstrap icon");
    $ok(trim($topic['label']) !== '' && trim($topic['blurb']) !== '', "topic '$tk' needs a label and a plain-words blurb");
    foreach ($topic['cards'] as $ck => [$label, $anchor, $terms]) {
        $ok(!isset($registryCards[$ck]), "block '$ck' is listed in more than one topic");
        $registryCards[$ck] = [$tk, $anchor, $label];
        $ok(trim($label) !== '' && trim($terms) !== '', "block '$ck' needs a name and search words");
    }
}
foreach ($openKeys as $k) { $ok(isset($registryCards[$k]), "block '$k' is on the page but in no topic"); }
foreach (array_keys($registryCards) as $k) { $ok(in_array($k, $openKeys, true), "block '$k' is in a topic but not on the page"); }

/* the id the registry promises must really exist on its block */
foreach ($registryCards as $ck => [$tk, $anchor, $label]) {
    $body = $blocks[$ck] ?? '';
    $ok(str_contains($body, 'id="' . $anchor . '"') || str_contains($pageSrc, '<div class="card bg-body-tertiary border-secondary mb-4" id="' . $anchor . '"'),
        "block '$ck' has no element with id=\"$anchor\" for its link to land on");
}

/* only the current topic's blocks are shown (functional) */
foreach (SETTINGS_HUB_TOPICS as $tk => $topic) {
    settingsHubSetCurrent($tk);
    foreach ($registryCards as $ck => [$owner]) {
        $ok(settingsHubShow($ck) === ($owner === $tk), "settingsHubShow('$ck') wrong while topic '$tk' is open");
    }
}
settingsHubSetCurrent(null);
foreach (array_keys($registryCards) as $ck) { $ok(!settingsHubShow($ck), "block '$ck' leaks onto the hub front page"); }

/* ---- (2) saves ------------------------------------------------------------ */
$code = $stripC($pageSrc);
preg_match_all("~\\\$action === '([a-z_]+)'~", $code, $hm);
$handled = array_unique($hm[1]);
$formActions = [];
foreach ($blocks as $k => $body) {
    preg_match_all('~name="action" value="([a-z_]+)"~', $body, $fm);
    foreach ($fm[1] as $a) { $formActions[$a][] = $k; }
}
foreach ($handled as $a) {
    $ok(isset($formActions[$a]) || $a === 'test_email' || $a === 'captcha_probe', "the page handles '$a' but no block has a form for it");
}
foreach ($formActions as $a => $in) {
    $ok(in_array($a, $handled, true), "a form posts '$a' but the page has no handler");
}
/* test_email / captcha_probe are buttons inside a block (value="test_email") */
$ok(str_contains($blocks['email'] ?? '', 'value="test_email"'), "the 'Send test email' button left the Email block");
$ok(str_contains($blocks['captcha'] ?? '', 'value="captcha_probe"'), "the captcha probe form left the CAPTCHA block");
/* a form must post back to the page it is on, so a save stays on its topic */
foreach ($blocks as $k => $body) {
    $ok(!preg_match('~<form[^>]*\baction="~i', $body), "block '$k' has a form with a fixed action address (a save would leave its topic)");
}

/* ---- (6) plumbing untouched ----------------------------------------------- */
$ok(str_contains($code, "userHasEntitlement('manage_configuration'"), 'the manage_configuration gate is gone');
$ok(str_contains($code, 'validateCsrfRequest('), 'the CSRF check is gone');
$ok(str_contains($code, "'integration_test'"), 'the integration_test reply is gone');
$ok(substr_count($pageSrc, 'respond') >= 1, 'the respond=json envelope is gone');
$gatePos = strpos($code, "adminDenyEntitlement('manage_configuration')");
$hubPos  = strpos($code, 'settingsHubResolve(');
$ok($gatePos !== false && $hubPos !== false && $gatePos < $hubPos, 'the hub must be resolved only after the permission check');

/* ---- (3) the hub lists every topic ---------------------------------------- */
$ok(str_contains($pageSrc, 'foreach (SETTINGS_HUB_TOPICS as $_tk => $_tp)'), 'the hub front page no longer loops over every topic');
$ok(str_contains($pageSrc, 'name="q"') && str_contains($pageSrc, 'settingsHubSearch('), 'the hub has no search box');
$ok(str_contains($pageSrc, '/manage/access'), 'the hub no longer links to the Access page');

/* ---- (4) old anchors ------------------------------------------------------ */
$map = settingsHubAnchorMap();
$ok(isset($map['captcha'], $map['feature-gating'], $map['pd-scope'], $map['email-instructions']), 'a known old anchor is missing from the jump map');
$links = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/appWeb/public_html', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!in_array($f->getExtension(), ['php', 'js', 'md'], true)) { continue; }
    $s = (string)file_get_contents($f->getPathname());
    if (preg_match_all('~/manage/configuration#([A-Za-z0-9_-]+)~', $s, $lm)) {
        foreach ($lm[1] as $a) { $links[$a][] = substr($f->getPathname(), strlen($root) + 1); }
    }
}
$ok($links !== [], 'found no old #anchor links to check - the scan is stale');
foreach ($links as $a => $files) {
    $ok(isset($map[$a]), "old link /manage/configuration#$a (" . $files[0] . ') no longer lands in any topic');
}
/* the jump script is on the hub and sends to a topic address */
$ok(str_contains($pageSrc, 'settingsHubAnchorMap()') && str_contains($pageSrc, "location.replace('/manage/configuration?topic='"), 'the hub lost its old-anchor jump script');

/* ---- (5) search ----------------------------------------------------------- */
foreach ($registryCards as $ck => [$tk, $anchor, $label]) {
    $hits = array_column(settingsHubSearch($label), 'card');
    $ok(in_array($ck, $hits, true), "searching for '$label' does not find block '$ck'");
}
$ok(settingsHubSearch('') === [], 'an empty search must find nothing');
$ok(settingsHubSearch('zzqqxx-nothing') === [], 'a nonsense search must find nothing');
$hitsEmail = array_column(settingsHubSearch('google'), 'topic');
$ok(in_array('email', $hitsEmail, true) && in_array('site', $hitsEmail, true), "'google' should find both email and search-engine settings");
$searchFn = '';
if (preg_match('~function settingsHubSearch\(.*?\n}\n~s', $hubSrc, $sm)) { $searchFn = $sm[0]; }
$ok($searchFn !== '', 'could not read the search function');
$ok(!preg_match('~getAppSetting|getDbMysqli|\$db\b|tblAppSettings~', $searchFn), 'the search must read only the topic words, never stored settings (secrets)');
$r = settingsHubResolve(['topic' => 'nope', 'q' => '  email  ']);
$ok($r['topic'] === null && $r['unknownTopic'] === true && $r['query'] === 'email', 'resolve: an unknown topic must fall back to the hub');
$r = settingsHubResolve(['topic' => ['x']]);
$ok($r['topic'] === null, 'resolve: an array topic must be ignored');
$r = settingsHubResolve(['topic' => 'email']);
$ok($r['topic'] === 'email', 'resolve: a real topic must be accepted');

if ($fail) {
    fwrite(STDERR, "FAIL: Settings hub guard:\n  - " . implode("\n  - ", $fail) . "\n");
    exit(1);
}
printf("PASS: Settings hub guard (%d checks, %d topics, %d blocks, %d old anchors)\n", $checks, count(SETTINGS_HUB_TOPICS), count($openKeys), count($links));
exit(0);
