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
    $ok(str_contains($body, 'id="' . $anchor . '"'),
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
/* The handler cannot be run here (it needs a database and a session), so each
   rule is pinned by WHERE it sits: the permission gate and the CSRF check must
   come before the first handler, and the handlers must sit in the branch that
   only runs after the CSRF check passed. Removing or moving any of them fails. */
$gatePos   = strpos($code, "adminDenyEntitlement('manage_configuration')");
$gateIf    = strpos($code, "if (!\$currentUser || !userHasEntitlement('manage_configuration', ");
$firstHandler = strpos($code, "\$action === '");
$firstPostUse = strpos($code, '$_POST');
$csrfIf = preg_match('~if \(!validateCsrfRequest\(\(string\)\(\$_POST\[\'csrf_token\'\] \?\? \'\'\)\)\) \{\s*\$csrfFailed = true;(.*?)\} else \{\s*\$action = \(string\)\(\$_POST\[\'action\'\] \?\? \'\'\);~s', $code, $cm, PREG_OFFSET_CAPTURE) ? $cm[0][1] : false;
$ok($gateIf !== false && $gatePos !== false && $gateIf < $gatePos, 'the manage_configuration permission check (with its denial) is gone');
$ok($gateIf !== false && $firstPostUse !== false && $gateIf < $firstPostUse, 'the permission check must come before any posted value is read');
$ok($csrfIf !== false, 'the CSRF check must wrap every handler: "if (!validateCsrfRequest(...)) { csrf failed } else { handlers }"');
$ok($csrfIf !== false && $firstHandler !== false && $csrfIf < $firstHandler, 'a handler runs before the CSRF check');
$ok($csrfIf !== false && $gateIf !== false && $gateIf < $csrfIf, 'the CSRF check must come after the permission check');
$ok($csrfIf !== false && strpos($code, "\$action === 'save_email'") > $csrfIf, 'the first save handler is no longer inside the CSRF-passed branch');
/* the json reply: only when the caller asks for it, and it answers with a json body */
$respPos = strpos($code, "(\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)(\$_POST['respond'] ?? '') === 'json'");
$ok($respPos !== false, "the respond=json envelope (only for a POST that asks for 'json') is gone");
$ok($respPos !== false && preg_match('~(json_encode|activityLogJsonEncode)\(~', substr($code, $respPos, 1500)) === 1, 'the respond=json envelope no longer answers with json');
$ok($respPos !== false && $csrfIf !== false && $respPos > $csrfIf, 'the respond=json envelope must come after the handlers it reports on');
$ok(str_contains($code, "(string)(\$_POST['action'] ?? '') === 'integration_test'") && str_contains($code, 'integrationTestDispatch('), 'the integration_test reply is gone');
$itPos = strpos($code, "=== 'integration_test'");
$itCsrf = $itPos === false ? false : strpos($code, 'validateCsrfRequest(', $itPos);
$itDispatch = $itPos === false ? false : strpos($code, 'integrationTestDispatch(', $itPos);
$ok($itCsrf !== false && $itDispatch !== false && $itCsrf < $itDispatch, 'integration_test must check CSRF before it tests anything');
$ok($gateIf !== false && $itPos !== false && $gateIf < $itPos, 'integration_test must come after the permission check');
$hubPos  = strpos($code, 'settingsHubResolve(');
$ok($gatePos !== false && $hubPos !== false && $gatePos < $hubPos, 'the hub must be resolved only after the permission check');

/* a posted action must open its own topic, whatever address it was posted to */
foreach ($handled as $a) {
    if ($a === 'integration_test') { continue; }
    $ok(isset(SETTINGS_HUB_ACTIONS[$a]), "the page handles '$a' but SETTINGS_HUB_ACTIONS does not say which block it belongs to");
}
foreach (SETTINGS_HUB_ACTIONS as $a => $blockKey) {
    $ok(in_array($a, $handled, true), "SETTINGS_HUB_ACTIONS lists '$a' but the page does not handle it");
    $ok(isset($registryCards[$blockKey]), "SETTINGS_HUB_ACTIONS sends '$a' to unknown block '$blockKey'");
    /* the form for the action sits in the block the table names */
    if (isset($formActions[$a])) { $ok(in_array($blockKey, $formActions[$a], true), "the form for '$a' is not in block '$blockKey'"); }
    $ok(settingsHubTopicForAction($a) === ($registryCards[$blockKey][0] ?? null), "settingsHubTopicForAction('$a') is wrong");
}
$ok(settingsHubTopicForAction('nope') === null && settingsHubTopicForAction('') === null, 'an unknown action must not pick a topic');
$ok(str_contains($code, "settingsHubTopicForAction((string)(\$_POST['action'] ?? ''))")
    && $hubPos !== false && strpos($code, 'settingsHubTopicForAction(') > $hubPos
    && strpos($code, 'settingsHubTopicForAction(') < strpos($code, 'settingsHubSetCurrent('), 'the page must choose the topic from the posted action before it picks the blocks to draw');

/* the topic page must scroll a #link clear of the fixed top bar */
$ok(preg_match('~\\.card\\[id\\]\\s*\\{[^}]*scroll-margin-top~', $pageSrc) === 1, 'cards with an id need scroll-margin-top so a #link does not hide the heading under the top bar');

/* ---- (3) the hub lists every topic ---------------------------------------- */
$ok(str_contains($pageSrc, 'foreach (SETTINGS_HUB_TOPICS as $_tk => $_tp)'), 'the hub front page no longer loops over every topic');
$ok(str_contains($pageSrc, 'name="q"') && str_contains($pageSrc, 'settingsHubSearch('), 'the hub has no search box');
$ok(str_contains($pageSrc, '/manage/access'), 'the hub no longer links to the Access page');

/* ---- (4) old anchors ------------------------------------------------------ */
$map = settingsHubAnchorMap();
$ok(isset($map['captcha'], $map['feature-gating'], $map['pd-scope'], $map['email-instructions']), 'a known old anchor is missing from the jump map');
$links = [];
$topicLinks = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/appWeb/public_html', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!in_array($f->getExtension(), ['php', 'js', 'md'], true)) { continue; }
    $s = (string)file_get_contents($f->getPathname());
    if (preg_match_all('~/manage/configuration\?topic=([a-z-]+)(?:#([A-Za-z0-9_-]+))?~', $s, $tm, PREG_SET_ORDER)) {
        foreach ($tm as $t) {
            $rel = substr($f->getPathname(), strlen($root) + 1);
            $ok(isset(SETTINGS_HUB_TOPICS[$t[1]]), "link $t[0] in $rel names a topic that does not exist");
            if (isset(SETTINGS_HUB_TOPICS[$t[1]]) && ($t[2] ?? '') !== '') {
                $anchors = array_column(SETTINGS_HUB_TOPICS[$t[1]]['cards'], 1);
                $ok(in_array($t[2], $anchors, true), "link $t[0] in $rel points at a block that is not in that topic");
            }
            $topicLinks++;
        }
    }
    if (preg_match_all('~/manage/configuration#([A-Za-z0-9_-]+)~', $s, $lm)) {
        foreach ($lm[1] as $a) { $links[$a][] = substr($f->getPathname(), strlen($root) + 1); }
    }
}
$ok($topicLinks >= 8, "found only $topicLinks direct topic links - the scan is stale");
foreach ($links as $a => $files) {
    $ok(isset($map[$a]), "old link /manage/configuration#$a (" . $files[0] . ') no longer lands in any topic');
}
/* the jump script is on the hub and sends to a topic address */
$ok(str_contains($pageSrc, 'settingsHubAnchorMap()') && str_contains($pageSrc, "location.replace('/manage/configuration?topic='"), 'the hub lost its old-anchor jump script');
$ok(str_contains($pageSrc, "encodeURIComponent(map[h][0]) + '#' + encodeURIComponent(map[h][1])"), 'the jump script must send map[h][0] as the topic and map[h][1] as the anchor');
$ok(str_contains($pageSrc, "addEventListener('hashchange'"), 'the jump script must also react when the # part changes after the page has loaded');
$ok(preg_match('~try \\{ h = decodeURIComponent\\(.*?\\} catch \\(e\\) \\{ return; \\}~s', $pageSrc) === 1, 'the jump script must ignore a broken # address instead of throwing');
/* the map really sends every old address to the topic that holds it */
foreach ($registryCards as $ck => [$tk, $anchor, $label]) {
    $ok(($map[$anchor] ?? null) === [$tk, $anchor] && ($map[$ck] ?? null) === [$tk, $anchor], "the jump map sends '$ck' to the wrong place");
}
/* every topic tile must open its OWN topic (a tile that links to the hub is a dead end) */
$tileUrls = [];
foreach (array_keys(SETTINGS_HUB_TOPICS) as $tk) {
    $u = settingsHubUrl($tk);
    $ok(str_contains($u, 'topic=' . rawurlencode($tk)), "the address for topic '$tk' does not name the topic");
    $tileUrls[$u] = true;
}
$ok(count($tileUrls) === count(SETTINGS_HUB_TOPICS), 'two topics share one address');
$ok(str_contains($pageSrc, 'href="<?= htmlspecialchars(settingsHubUrl($_tk), ENT_QUOTES'), 'each hub tile must link to settingsHubUrl($_tk) (its own topic)');
$ok(substr_count($pageSrc, 'settingsHubUrl($_tk)') === 1, 'only the hub tile loop may link with the loop topic');
/* nothing with an id may sit on the page outside a topic block (a new card that no topic shows) */
$outside = $pageSrc;
foreach ($openKeys as $k) {
    $a = strpos($outside, "settings-card:$k */ ?>");
    $b = strpos($outside, "/settings-card:$k */ ?>");
    if ($a !== false && $b !== false && $b > $a) { $outside = substr($outside, 0, $a) . substr($outside, $b); }
}
$outside = (string)preg_replace('~/\\*.*?\\*/~s', '', substr($outside, (int)strpos($outside, '<body>')));
$ok(!preg_match('~<div[^>]*class="[^"]*\\bcard\\b[^"]*"[^>]*\\bid="~', $outside), 'a card with an id sits outside every topic block - no topic would ever show it');
$ok(!preg_match('~<div[^>]*\\bid="[^"]*"[^>]*class="[^"]*\\bcard\\b~', $outside), 'a card with an id sits outside every topic block - no topic would ever show it');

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
