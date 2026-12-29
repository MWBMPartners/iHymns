<?php

declare(strict_types=1);

/**
 * iHymns - admin labels must be true (#2419 phase 0, phase 7)
 * ============================================================================
 *
 * ELI5: three kinds of untrue wording found in the access review, each now held in place by a check
 * that reads the tree (rule #34), so it cannot quietly drift again:
 *   1. a link to a part of another page (page#part) whose target part does not exist;
 *   2. the dashboard calling a page something different from the menu;
 *   3. a switch that is not connected to anything but is not labelled "not connected" (or the reverse:
 *      still labelled after it has been reconnected).
 *
 *   php tests/php/test-admin-label-honesty.php
 */

$repo   = dirname(__DIR__, 2);
$manage = $repo . '/appWeb/public_html/manage';
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripComments(string $src): string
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

/* ---- 1. every page#part link lands on a real part ---- */
echo "Links to a part of a page\n";
$pages = glob($manage . '/*.php') ?: [];
$ids = [];   /* page name => set of id="..." values (literal ones) */
foreach ($pages as $f) {
    $src = (string)file_get_contents($f);
    preg_match_all('/\bid="([A-Za-z][\w:-]*)"/', $src, $m);
    $ids[basename($f, '.php')] = array_flip($m[1]);
}
$checked = 0; $broken = [];
foreach ($pages as $f) {
    $src = (string)file_get_contents($f);
    /* The optional ?query is the Settings hub's ?topic=…#part form (#2419). */
    preg_match_all('#href="/manage/([a-z0-9-]+)(?:\?[^"\#]*)?\#([A-Za-z][\w:-]*)"#', $src, $links, PREG_SET_ORDER);
    foreach ($links as $l) {
        [, $target, $frag] = $l;
        if (!isset($ids[$target])) { continue; }   /* not a plain manage page (editor/, etc.) */
        /* setup-database.php builds one id="mig-<key>" per migration from the registry at run time, so a literal scan cannot see them. */
        if ($target === 'setup-database' && str_starts_with($frag, 'mig-')) { continue; }
        $checked++;
        if (!isset($ids[$target][$frag])) { $broken[] = basename($f) . " -> /manage/$target#$frag"; }
    }
}
chk('part-of-page links were found in the tree', $checked >= 5, (string)$checked);
chk('every link to a part of a page lands on a real part', $broken === [], implode('; ', $broken));

/* ---- 2. dashboard names equal menu names ---- */
echo "\nDashboard names\n";
$linksSrc = (string)file_get_contents($manage . '/includes/admin-links.php');
$menu = [];
preg_match_all("/\['([a-z0-9-]+)',\s*'(\/manage\/[a-z0-9\/-]+)',\s*'[^']*',\s*'([^']+)',/", $linksSrc, $mm, PREG_SET_ORDER);
foreach ($mm as $row) { $menu[rtrim($row[2], '/')] = $row[3]; }
chk('the menu list was read', count($menu) > 30, (string)count($menu));
$idx = stripComments((string)file_get_contents($manage . '/index.php'));
preg_match_all("/\['([a-z0-9-]+)',\s*(?:'[a-z_]+'|null),\s*'(\/manage\/[a-z0-9\/-]+)',\s*'[^']*',\s*'([^']+)',/", $idx, $cards, PREG_SET_ORDER);
chk('the dashboard cards were read', count($cards) >= 15, (string)count($cards));
$mismatch = [];
foreach ($cards as $c) {
    $href = rtrim($c[2], '/');
    if (!isset($menu[$href])) { continue; }
    if (html_entity_decode($c[3]) !== html_entity_decode($menu[$href])) { $mismatch[] = "$href dashboard='{$c[3]}' menu='{$menu[$href]}'"; }
}
chk('every dashboard card is named exactly as its menu entry', $mismatch === [], implode('; ', $mismatch));

/* ---- 3. a disconnected switch says so; a connected one does not ---- */
echo "\nInvite-only switch\n";
$gate = stripComments((string)file_get_contents($repo . '/appWeb/public_html/includes/channel_gate.php'));
$disconnected = false;
if (preg_match('/function enforceChannelGate\([^)]*\): void\s*\{(.*?)\n\}\n/s', $gate, $fm)) {
    $body = $fm[1];
    $pos  = strpos($body, 'channelGateOnFor');
    $head = $pos === false ? $body : substr($body, 0, $pos);
    $depth = 0; $disconnected = false;
    foreach (token_get_all('<?php ' . $head) as $t) {
        $s = is_array($t) ? $t[1] : $t;
        if ($s === '{') { $depth++; } elseif ($s === '}') { $depth--; }
        elseif (is_array($t) && $t[0] === T_RETURN && $depth === 0) { $disconnected = true; }
    }
}
chk('the gate function was found', isset($fm[1]));
foreach (['entitlements.php' => 'channel_gate_sites', 'groups.php' => 'Alpha and Beta ticks'] as $file => $anchor) {
    $src = (string)file_get_contents($manage . '/' . $file);
    chk("$file mentions the switch it labels", str_contains($src, $anchor));
    $says = (bool)preg_match('/not connected/i', $src);
    chk("$file " . ($disconnected ? 'says' : 'does not say') . " 'not connected' to match the gate", $says === $disconnected);
}

/* ---- 4. phase 7: messages are announced, and there is one main landmark per page ---- */
echo "\nMessages and landmarks (every manage page, read from the tree)\n";
$silent = []; $mains = [];
foreach ($pages as $f) {
    $src = stripComments((string)file_get_contents($f));
    if (preg_match_all('/<div class="alert [^"<>]*"([^<>]*)>/', $src, $am, PREG_SET_ORDER)) {
        foreach ($am as $a) { if (!str_contains($a[1], 'role=')) { $silent[] = basename($f); } }
    }
    if (preg_match('/(?m)^\s*<main\b/', $src)) { $mains[] = basename($f); }
}
chk('every alert box has a role, so a screen reader announces it', $silent === [], implode(', ', array_unique($silent)));
chk('no page adds a second <main> inside the shared one', $mains === [], implode(', ', $mains));
echo $fail === 0 ? "\nOK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
