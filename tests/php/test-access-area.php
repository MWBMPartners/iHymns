<?php

declare(strict_types=1);

/**
 * iHymns — Access area guard (#2419, D-132)
 *
 * ELI5: the access pages became tabs of ONE page. This proves, from the files
 * themselves, that (1) every old address still opens a tab (or is on the
 * "stays separate" list), (2) the menu has exactly one Access entry and none of
 * the old ones, (3) each tab's permission is the permission its old page checks,
 * (4) the page frame partials step aside when embedded, and (5) the word "tier"
 * is not in any tab label. Lists are derived from the tree, not typed here.
 *
 * Usage: php tests/php/test-access-area.php   (exit 0 = pass)
 */

$root   = dirname(__DIR__, 2);
$manage = $root . '/appWeb/public_html/manage';
$strip  = static fn(string $s): string => preg_replace('~/\*.*?\*/~s', '', $s) ?? $s;
$fail   = [];
$checks = 0;

$area = (string)file_get_contents($manage . '/includes/access-area.php');
$areaCode = $strip($area);

/* Parse the registry constants out of the source (never a typed copy). */
preg_match_all("~'([a-z-]+)'\s*=>\s*\['([a-z]+)',\s*'([a-z]+)'\]~", $areaCode, $lm, PREG_SET_ORDER);
$legacy = [];
foreach ($lm as $r) { $legacy[$r[1]] = [$r[2], $r[3]]; }
preg_match_all("~'page'\s*=>\s*'([a-z-]+)',\s*'entitlement'\s*=>\s*'([a-z_]+)'~", $areaCode, $vm, PREG_SET_ORDER);
$views = [];
foreach ($vm as $r) { $views[$r[1]] = $r[2]; }
preg_match("~ACCESS_AREA_STANDALONE\s*=\s*\[(.*?)\];~s", $areaCode, $sm);
preg_match_all("~'([a-z-]+)'\s*=>~", $sm[1] ?? '', $sa);
$standalone = $sa[1] ?? [];

if (count($views) < 7 || count($legacy) < 7) { $fail[] = 'registry parse found too little (' . count($views) . ' views, ' . count($legacy) . ' legacy) - regex stale'; }

/* The set of OLD pages = every page that was in the old Access nav group: derive
   from the registry + the standalone list, then require each file to exist. */
$oldPages = array_merge(array_keys($legacy), $standalone);
foreach ($oldPages as $pg) {
    $checks++;
    $file = "$manage/$pg.php";
    if (!is_file($file)) { $fail[] = "$pg.php is missing"; continue; }
    $src = $strip((string)file_get_contents($file));
    if (isset($legacy[$pg])) {
        /* (1) the old address redirects to its tab */
        if (!str_contains($src, "accessAreaLegacyRedirect('$pg')")) { $fail[] = "$pg.php does not call accessAreaLegacyRedirect('$pg')"; }
        /* (3) the tab's permission == the page's own check */
        $ent = $views[$pg] ?? null;
        if ($ent === null) { $fail[] = "$pg has a legacy mapping but no tab view"; }
        elseif (!str_contains($src, "userHasEntitlement('$ent'")) { $fail[] = "$pg.php never checks '$ent' that its tab advertises"; }
        $checks += 2;
    }
}
/* every tab view points at a legacy-mapped page, and every mapping at a view */
foreach (array_keys($views) as $pg) { if (!isset($legacy[$pg])) { $fail[] = "tab view '$pg' has no old-address mapping"; } }
foreach (array_keys($legacy) as $pg) { if (!isset($views[$pg])) { $fail[] = "old address '$pg' maps to no tab view"; } }

/* (2) the menu: one access entry, none of the old ones (entitlements stays reachable, not in the menu) */
$links = $strip((string)file_get_contents($manage . '/includes/admin-links.php'));
preg_match_all("~^\s*\['([a-z0-9-]+)',\s*'(/manage/[^']*)'~m", $links, $nm, PREG_SET_ORDER);
$ids = array_column($nm, 1);
$checks++;
if (count(array_keys($ids, 'access', true)) !== 1) { $fail[] = 'the menu must have exactly one "access" entry'; }
foreach ($oldPages as $pg) { if (in_array($pg, $ids, true)) { $fail[] = "the menu still lists '$pg' separately"; } }
if (!file_exists($manage . '/access.php')) { $fail[] = 'access.php missing'; }
else {
    $host = $strip((string)file_get_contents($manage . '/access.php'));
    if (!str_contains($host, "userHasEntitlement('manage_access_tiers'")) { $fail[] = 'access.php must name the menu entitlement manage_access_tiers'; }
    if (!str_contains($host, "_ihymnsAccessEmbed")) { $fail[] = 'access.php does not set the embed flag'; }
}

/* (4) the four frame partials step aside when embedded */
foreach (['head-libs', 'head-favicon', 'admin-nav', 'admin-footer'] as $part) {
    $checks++;
    if (!str_contains((string)file_get_contents("$manage/includes/$part.php"), "_ihymnsAccessEmbed")) { $fail[] = "$part.php ignores the embed flag (the tab would draw a second menu/footer)"; }
}

/* (5) wording: no "tier" in any user-visible tab label */
preg_match_all("~'label'\s*=>\s*'([^']*)'~", $areaCode, $lb);
foreach ($lb[1] as $label) { $checks++; if (stripos($label, 'tier') !== false) { $fail[] = "tab label uses 'tier': $label"; } }

/* (6) behaviour: legacy redirect really redirects a page GET, keeps its query, and skips posts/data calls */
require_once $manage . '/includes/access-area.php';
$checks++;
$probe = "<?php declare(strict_types=1); define('X',1); \$_SERVER['SCRIPT_FILENAME']='probe.php'; \$_SERVER['REQUEST_METHOD']=\$argv[1]; \$_GET=json_decode(\$argv[2],true); \$_SERVER['HTTP_ACCEPT']=\$argv[3] ?? ''; require " . var_export($manage . '/includes/access-area.php', true) . "; accessAreaLegacyRedirect('tiers'); echo 'NOREDIRECT';";
$tmp = sys_get_temp_dir() . '/access-area-probe-' . getmypid() . '.php';
file_put_contents($tmp, $probe);
$php = static function (string ...$a) use ($tmp): string { return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'); };
$cases = [
    ['GET',  '{}',                       '',                 false, 'plain GET redirects'],
    ['POST', '{}',                       '',                 true,  'POST is left alone'],
    ['GET',  '{"action":"wizard_status"}', '',               true,  'GET with an action (data call) is left alone'],
    ['GET',  '{}',                       'application/json', true,  'JSON request is left alone'],
];
foreach ($cases as [$m, $g, $acc, $expectNo, $why]) {
    $out = $php($m, $g, $acc);
    $isNo = str_contains($out, 'NOREDIRECT');
    if ($isNo !== $expectNo) { $fail[] = "redirect behaviour wrong: $why"; }
    $checks++;
}
@unlink($tmp);

if ($fail) {
    fwrite(STDERR, "FAIL: Access area guard:\n  - " . implode("\n  - ", $fail) . "\n");
    exit(1);
}
printf("PASS: Access area guard (%d checks, %d tab views, %d old addresses, %d standalone)\n", $checks, count($views), count($legacy), count($standalone));
exit(0);
