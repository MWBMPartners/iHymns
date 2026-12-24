<?php

declare(strict_types=1);

/**
 * iHymns - one list of avatar choices, and PHP and JavaScript agree on it (accounts plan W11, #2300)
 * ============================================================================
 *
 * ELI5
 * ----
 * There used to be four typed copies of "the avatar services" (the API, the Settings page, the header code
 * and the PHP resolver) and they could drift. Now the PHP list `userAvatarServices()` is the only list, the
 * browser file `avatar-services.js` is its one twin, and everything else reads one of the two. This guard
 * proves the twin matches, that nobody has typed a second copy, and that nothing is sent to an outside
 * service unless the person chose one.
 *
 * Detailed (everything is derived from the tree; rule #34)
 *  1. THE TWIN. The keys, order, external flags, selectable flags and address templates parsed from
 *     avatar-services.js equal userAvatarServices(). The colour list equals USER_AVATAR_COLOURS.
 *  2. SAME ANSWERS. Node runs the JavaScript functions on a set of names and addresses; PHP runs its own on the
 *     same inputs; initials, colours, hashes, effective choices and the address for an outside service must match
 *     exactly (NOT RUN if Node is missing).
 *  3. READABLE. Every colour gives white text a WCAG contrast of at least 4.5:1.
 *  4. NO SECOND COPY. Every file under appWeb/public_html that names an outside service's host is on a short
 *     reviewed list (the list file, its twin, and the privacy page's policy links). The API check, the Settings
 *     page and the header code contain none, and the Settings page draws its choices from userAvatarServices().
 *  5. NOTHING UNLESS CHOSEN. With no choice, "initials", "none", an unknown value, or "upload" with no photo, no
 *     address is produced (so no outside request); only gravatar, libravatar and dicebear (with an email) give one.
 *     The same holds for the JavaScript resolver.
 *  6. The API takes its allowed values from the list.
 *
 * Mutation proofs are recorded in the W11 commit: a service added to PHP only, a colour changed in JS only, the
 * hash changed in JS only, a typed list put back in api.php, and a default of "gravatar" put back.
 *
 *   php tests/php/test-avatar-services-lockstep.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/avatar.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$jsPath = getenv('IHYMNS_AVATAR_GUARD_JS') ?: $web . '/js/modules/avatar-services.js';
$js = (string)file_get_contents($jsPath);
$jsCode = (string)preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"`])//[^\n]*#'], '', $js);

echo "1. the twin matches\n";
$jsServices = [];
if (preg_match('/export const AVATAR_SERVICES = \[(.*?)\n\];/s', $jsCode, $m)) {
    preg_match_all("/\{\s*key:\s*'(\w+)',\s*external:\s*(true|false),\s*selectable:\s*(true|false),\s*url:\s*(null|'[^']*')\s*\}/", $m[1], $rows, PREG_SET_ORDER);
    foreach ($rows as $r) {
        $jsServices[$r[1]] = ['external' => $r[2] === 'true', 'selectable' => $r[3] === 'true', 'url' => $r[4] === 'null' ? null : trim($r[4], "'")];
    }
}
$phpServices = [];
foreach (userAvatarServices() as $k => $d) {
    $phpServices[$k] = ['external' => $d['external'], 'selectable' => $d['selectable'], 'url' => $d['url']];
}
chk('the JavaScript list was found and is not empty (' . count($jsServices) . ' entries)', count($jsServices) >= 5);
chk('same keys in the same order', array_keys($jsServices) === array_keys($phpServices), json_encode(array_keys($jsServices)) . ' vs ' . json_encode(array_keys($phpServices)));
chk('same external flags, selectable flags and address templates', $jsServices === $phpServices);
chk('USER_AVATAR_SERVICES (the constant older code names) is exactly the keys of the list', USER_AVATAR_SERVICES === array_keys($phpServices));
$jsColours = [];
if (preg_match('/export const AVATAR_COLOURS = \[(.*?)\];/s', $jsCode, $m)) { preg_match_all("/'(#[0-9a-f]{6})'/", $m[1], $cm); $jsColours = $cm[1]; }
chk('the same colours in the same order', $jsColours === USER_AVATAR_COLOURS && count($jsColours) >= 8);
chk('an outside service is exactly one that has an address template, and "initials", "upload" and "none" send nothing',
    array_keys(array_filter($phpServices, fn($d) => $d['external'])) === array_keys(array_filter($phpServices, fn($d) => $d['url'] !== null))
    && !$phpServices['initials']['external'] && !$phpServices['upload']['external'] && !$phpServices['none']['external']);
chk('"none" is kept for older apps but never offered', $phpServices['none']['selectable'] === false && $phpServices['initials']['selectable'] === true);

echo "2. the same answers\n";
$vectors = [
    ['Lance Manasse', 'lance.manasse', 'Lance@Example.org'],
    ['', 'alice', 'a@b.co'],
    ['Madonna', 'm', ''],
    ['  Ada   Lovelace  Byron ', 'ada', 'ada@example.org'],
    ['Émile Zola', 'émile', 'e@example.org'],
    ['ßtraße ünder', 'x', 'x@example.org'],
    ['李 小龍', 'bruce', 'b@example.org'],
    ['', '', ''],
    ['😀 Smile', 'smile', 's@example.org'],
];
$expect = [];
foreach ($vectors as [$dn, $un, $em]) {
    $expect[] = [
        'initials' => userAvatarInitials($dn, $un),
        'colour'   => userAvatarColour($un),
        'hash'     => userAvatarSeedHash(mb_strtolower(trim($un), 'UTF-8')),
        'gravatar' => userAvatarExternalUrl('gravatar', $em, 64),
        'dicebear' => userAvatarExternalUrl('dicebear', $em, 64),
    ];
}
$effective = [];
foreach ([null, '', 'initials', 'upload', 'gravatar', 'none', 'bogus', 'GRAVATAR', ' Dicebear '] as $v) {
    $effective[] = userAvatarEffectiveService($v);
}
$node = trim((string)@shell_exec('command -v node'));
if ($node === '') {
    echo "  SKIP  Node is not installed - the JavaScript-side answers were NOT RUN.\n";
} else {
    $mod = 'file://' . $jsPath;
    $code = "const m = await import(" . json_encode($mod) . ");\n"
        . "const v = " . json_encode($vectors, JSON_UNESCAPED_UNICODE) . ";\n"
        . "const ev = " . json_encode([null, '', 'initials', 'upload', 'gravatar', 'none', 'bogus', 'GRAVATAR', ' Dicebear ']) . ";\n"
        . "const out = {rows: [], eff: ev.map(x => m.effectiveService(x))};\n"
        . "for (const [dn, un, em] of v) {\n"
        . "  const g = await m.resolveAvatar({username: un, display_name: dn, email: em, avatar_service: 'gravatar'}, 64);\n"
        . "  const d = await m.resolveAvatar({username: un, display_name: dn, email: em, avatar_service: 'dicebear'}, 64);\n"
        . "  out.rows.push({initials: m.avatarInitials(dn, un), colour: m.avatarColour(un), hash: m.avatarSeedHash(un.trim().toLowerCase()), gravatar: g.type === 'external' ? g.url : null, dicebear: d.type === 'external' ? d.url : null});\n"
        . "}\n"
        . "console.log(JSON.stringify(out));\n";
    $tmp = tempnam(sys_get_temp_dir(), 'avjs') . '.mjs';
    file_put_contents($tmp, $code);
    $raw = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    $got = json_decode($raw, true);
    chk('the JavaScript ran and answered', is_array($got), substr($raw, 0, 300));
    if (is_array($got)) {
        foreach ($vectors as $i => [$dn, $un, $em]) {
            $label = json_encode($dn, JSON_UNESCAPED_UNICODE) . '/' . json_encode($un, JSON_UNESCAPED_UNICODE);
            chk("initials agree for $label", ($got['rows'][$i]['initials'] ?? null) === $expect[$i]['initials'], json_encode([$got['rows'][$i]['initials'] ?? null, $expect[$i]['initials']], JSON_UNESCAPED_UNICODE));
            chk("colour and colour hash agree for $label", ($got['rows'][$i]['colour'] ?? null) === $expect[$i]['colour'] && ($got['rows'][$i]['hash'] ?? null) === $expect[$i]['hash']);
            chk("outside-service addresses agree for $label", array_key_exists('gravatar', $got['rows'][$i] ?? []) && $got['rows'][$i]['gravatar'] === $expect[$i]['gravatar'] && array_key_exists('dicebear', $got['rows'][$i] ?? []) && $got['rows'][$i]['dicebear'] === $expect[$i]['dicebear']);
        }
        chk('the effective choice agrees for null, empty, each key, unknown, upper case and padded values', ($got['eff'] ?? null) === $effective, json_encode([$got['eff'] ?? null, $effective]));
    }
}

echo "3. every colour is readable under white text\n";
$lum = static function (string $hex): float {
    $c = array_map(static fn($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
    $c = array_map(static fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
foreach (USER_AVATAR_COLOURS as $hex) {
    $ratio = 1.05 / ($lum($hex) + 0.05);
    chk("$hex gives white text a contrast of " . round($ratio, 2) . ':1 (needs 4.5)', $ratio >= 4.5);
}

echo "4. no second typed copy\n";
$hosts = '/gravatar\.com|libravatar\.org|dicebear\.com/i';
$allowed = ['includes/avatar.php', 'js/modules/avatar-services.js', 'includes/pages/privacy.php'];
$found = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!preg_match('/\.(php|js|mjs|html|yaml|json)$/', $rel) || str_starts_with($rel, 'vendor/') || str_contains($rel, '/vendor/') || str_starts_with($rel, 'lib/')) { continue; }
    if (preg_match($hosts, (string)file_get_contents($f->getPathname()))) { $found[] = $rel; }
}
sort($found);
$unexpected = array_values(array_diff($found, $allowed));
chk('the outside services are named only in the list, its twin and the privacy page (' . implode(', ', $found) . ')', $unexpected === [], implode(', ', $unexpected));
chk('the list and its twin both name them (the scan is looking at something)', in_array('includes/avatar.php', $found, true) && in_array('js/modules/avatar-services.js', $found, true));
$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'auth_update_avatar_service':"), 4000);
chk('the API check reads the list (userAvatarNormaliseService / userAvatarServiceKeys) and types no service name', str_contains($case, 'userAvatarNormaliseService(') && str_contains($case, 'userAvatarServiceKeys()') && !preg_match("/'(gravatar|libravatar|dicebear)'/", $case));
$settings = (string)file_get_contents($web . '/includes/pages/settings.php');
chk('the Settings page draws its choices from userAvatarServices() and types no service name', str_contains($settings, 'foreach (userAvatarServices()') && !preg_match('/value="(gravatar|libravatar|dicebear)"/', $settings));
$ua = (string)file_get_contents($web . '/js/modules/user-auth.js');
chk('the header code asks resolveAvatar() and no longer builds service addresses itself', str_contains($ua, 'resolveAvatar(') && !preg_match('/gravatar|libravatar|dicebear/i', (string)preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"`])//[^\n]*#'], '', $ua)));
$sjs = (string)preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"`])//[^\n]*#'], '', (string)file_get_contents($web . '/js/modules/settings.js'));
chk('settings.js types no service name', !preg_match('/gravatar|libravatar|dicebear/i', $sjs));
chk('the admin page header uses the shared resolver and no longer calls userAvatarUrl()', str_contains((string)file_get_contents($web . '/manage/includes/admin-nav.php'), 'userAvatarResolve(') && !str_contains((string)file_get_contents($web . '/manage/includes/admin-nav.php'), 'userAvatarUrl('));

echo "5. nothing is sent unless the person chose a service\n";
$u = ['username' => 'sam', 'display_name' => 'Sam Smith', 'email' => 'sam@example.org'];
foreach ([null, '', 'initials', 'none', 'bogus', 'upload'] as $choice) {
    $r = userAvatarResolve($u + ['avatar_service' => $choice], null);
    chk('choice ' . json_encode($choice) . ' with no photo gives initials and no address', $r['type'] === 'initials' && $r['url'] === null);
}
chk('"upload" with a photo gives the photo address on this site', userAvatarResolve($u + ['avatar_service' => 'upload'], str_repeat('a', 32))['url'] === '/avatar?id=' . str_repeat('a', 32));
foreach (['gravatar', 'libravatar', 'dicebear'] as $choice) {
    $r = userAvatarResolve($u + ['avatar_service' => $choice], null);
    chk("choice \"$choice\" gives an outside address, and it holds the hash, never the email", $r['type'] === 'external' && str_contains((string)$r['url'], hash('sha256', 'sam@example.org')) && !str_contains((string)$r['url'], 'sam@') && !str_contains((string)$r['url'], 'example.org'));
}
chk('an outside choice with no email address gives initials, not a request', userAvatarResolve(['username' => 'sam', 'display_name' => 'S', 'email' => '', 'avatar_service' => 'gravatar'], null)['type'] === 'initials');
chk('the older helper userAvatarUrl() also no longer defaults to an outside service', userAvatarUrl('sam@example.org', 64, null) === '/assets/avatar-fallback.svg');
chk('the php file has no default service of "gravatar"', !preg_match("/\\?\\?\\s*'gravatar'/", (string)file_get_contents($web . '/includes/avatar.php')));
chk('a normalised value is null for empty, false for unknown', userAvatarNormaliseService('') === null && userAvatarNormaliseService('nope') === false && userAvatarNormaliseService(' GRAVATAR ') === 'gravatar' && userAvatarNormaliseService(5) === false);

exit($fail === 0 ? 0 : 1);
