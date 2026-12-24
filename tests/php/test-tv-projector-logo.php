<?php

declare(strict_types=1);

/**
 * iHymns — the church logo offered to the Apple TV projector (L2, #2338)
 * ============================================================================
 * ELI5: when an Apple TV joins a service as the venue screen, `service_join`
 * may tell it the church's name and where to load a PNG logo. This test proves
 * the cases where NOTHING may be sent: a phone follower, another channel, no
 * church on the session, an SVG-only church, an inactive picture; and that the
 * picture rules are right (PNG only, an address the TV can load, no white logo
 * offered for a light backdrop). The "unlicensed church" case needs real rows,
 * so it is covered two ways: a source guard that the licence core is called
 * BEFORE anything is read or sent, and (NOT RUN without MySQL) nothing else.
 *
 * PART A (no DB) — behaviour of the pure helpers + fail-closed on any DB error
 * PART B (no DB) — source wiring in api.php / service_mode.php (tree-derived)
 *
 * MUTATION PROOF (rule #34) is recorded in the commit body.
 *
 *   php tests/php/test-tv-projector-logo.php
 *
 * @see appWeb/public_html/includes/service_mode.php  serviceMode_projectorOrgBranding()
 * @see https://github.com/MWBMPartners/iHymns/issues/2338
 */

$pub = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $pub . '/includes/service_mode.php';

$failures = [];
$checks   = 0;
$expect   = static function (bool $ok, string $msg) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $msg;
    }
};

/* ---- PART A: the pure gates ---------------------------------------------- */

$sess = ['Id' => 7, 'OrgId' => 12, 'Channel' => 'prod'];
$expect(serviceMode_projectorBrandingOrgId($sess, 'projector', 'prod') === 12, 'projector on its own channel with an org gets the org id');
$expect(serviceMode_projectorBrandingOrgId($sess, 'congregant', 'prod') === null, 'a congregant (non-projector) gets no branding');
$expect(serviceMode_projectorBrandingOrgId($sess, '', 'prod') === null, 'an unknown role gets no branding');
$expect(serviceMode_projectorBrandingOrgId($sess, 'projector', 'dev') === null, 'a session on ANOTHER channel gets no branding');
$expect(serviceMode_projectorBrandingOrgId(['OrgId' => 12], 'projector', 'prod') === null, 'a row with no Channel gets no branding');
$expect(serviceMode_projectorBrandingOrgId(['OrgId' => null, 'Channel' => 'prod'], 'projector', 'prod') === null, 'a session with no organisation gets no branding');
$expect(serviceMode_projectorBrandingOrgId(['OrgId' => 0, 'Channel' => 'prod'], 'projector', 'prod') === null, 'organisation 0 gets no branding');

/* ---- PART A: logo choice (PNG only, themed resolver) ---------------------- */

$row = static fn(string $kind, string $variant, string $mime = 'image/png', int $active = 1, string $sha = 'abc'): array =>
    ['Kind' => $kind, 'Variant' => $variant, 'Mime' => $mime, 'IsActive' => $active, 'Sha256' => $sha];

$expect(serviceMode_projectorLogoFromRows(12, []) === null, 'no logos -> no picture');
$expect(serviceMode_projectorLogoFromRows(12, [$row('emblem', 'default', 'image/svg+xml')]) === null, 'an SVG-only church gets no picture address');
$expect(serviceMode_projectorLogoFromRows(12, [$row('emblem', 'default', 'image/png', 0)]) === null, 'an inactive PNG is never offered');
$expect(serviceMode_projectorLogoFromRows(12, [$row('primary', 'default')]) === null, "a kind the projector ladder does not list is never substituted");

$one = serviceMode_projectorLogoFromRows(12, [$row('emblem', 'default', 'image/png', 1, 'h1')]);
$expect($one !== null && $one['type'] === 'image/png', 'a PNG emblem is offered as image/png');
$expect($one !== null && $one['url'] === '/org-logo?org=12&kind=emblem&variant=default&v=h1', 'the address is the extensionless /org-logo alias with org, kind, variant and hash');
$expect($one !== null && !str_contains($one['url'], '.php'), 'the address never contains .php (the web server blocks it)');
$expect($one !== null && ($one['lightUrl'] ?? '') === $one['url'], 'one emblem serves both backdrops');

/* SVG for 'default' but PNG for 'dark': the PNG row alone is used, the SVG row is ignored. */
$mixed = serviceMode_projectorLogoFromRows(12, [
    $row('emblem', 'default', 'image/svg+xml'), $row('emblem', 'dark', 'image/png', 1, 'dk'),
]);
$expect($mixed !== null && str_contains($mixed['url'], 'variant=dark'), 'only the PNG variant is chosen when the default is SVG');
$expect($mixed !== null && !isset($mixed['lightUrl']), 'no light picture when only a dark PNG exists');

/* A light backdrop must never be offered the light-on-dark `reversed` default. */
$rev = serviceMode_projectorLogoFromRows(12, [$row('reversed', 'default', 'image/png', 1, 'rv')]);
$expect($rev !== null && str_contains($rev['url'], 'kind=reversed'), 'a reversed-only church still gets a picture for the dark backdrops');
$expect($rev !== null && !isset($rev['lightUrl']), 'a reversed-only church is NOT offered that white logo for a light backdrop');

$both = serviceMode_projectorLogoFromRows(12, [
    $row('emblem', 'dark', 'image/png', 1, 'd'), $row('emblem', 'light', 'image/png', 1, 'l'),
]);
$expect($both !== null && str_contains($both['url'], 'variant=dark') && str_contains($both['lightUrl'] ?? '', 'variant=light'),
    'both themed PNGs are sent, dark for url and light for lightUrl');

/* ---- PART A: the response fields ----------------------------------------- */

$expect(serviceMode_projectorBrandingFields(null) === [], 'no branding adds no response keys at all');
$expect(serviceMode_projectorBrandingFields(['orgName' => 'St Mary', 'orgLogo' => null]) === ['orgName' => 'St Mary'], 'a name without a picture sends only the name');
$expect(serviceMode_projectorBrandingFields(['orgName' => '', 'orgLogo' => $one]) === ['orgLogo' => $one], 'a picture without a name sends only the picture');

/* ---- PART A: nothing touches the database unless every cheap gate passes --- */

ini_set('error_log', '/dev/null');
$GLOBALS['__tvLogoPrepares'] = 0;
$boom = new class extends mysqli {
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare(string $query) { $GLOBALS['__tvLogoPrepares']++; throw new RuntimeException('db touched'); }
};
serviceMode_projectorOrgBranding($boom, $sess, 'congregant', 'prod', str_repeat('a', 43));
serviceMode_projectorOrgBranding($boom, $sess, 'projector', 'dev', str_repeat('a', 43));
serviceMode_projectorOrgBranding($boom, ['OrgId' => null, 'Channel' => 'prod'], 'projector', 'prod', str_repeat('a', 43));
$expect($GLOBALS['__tvLogoPrepares'] === 0, 'a non-projector, another channel or no organisation never reaches the database');
$expect(serviceMode_projectorOrgBranding($boom, $sess, 'projector', 'prod', str_repeat('a', 43)) === null, 'any database error fails closed: nothing is sent');
$expect($GLOBALS['__tvLogoPrepares'] >= 1, 'a valid projector request does reach the licence check');

/* ---- PART B: source wiring ------------------------------------------------ */

$strip = static function (string $src): string {
    $src = (string)preg_replace_callback('#/\*.*?\*/#s', static fn(array $m) => str_repeat("\n", substr_count($m[0], "\n")), $src);
    return (string)preg_replace('#(^|\s)//[^\n]*#', '$1', $src);
};
$api = $strip((string)file_get_contents($pub . '/api.php'));
$sm  = $strip((string)file_get_contents($pub . '/includes/service_mode.php'));

$start = strpos($api, "case 'service_join': {");
$end   = strpos($api, "case 'service_poll': {");
$join  = ($start !== false && $end !== false && $end > $start) ? substr($api, $start, $end - $start) : '';
$expect($join !== '', 'found the service_join case in api.php');
$expect(str_contains($join, 'serviceMode_projectorOrgBranding(') && str_contains($join, 'serviceMode_projectorBrandingFields('),
    'service_join builds its branding through the shared helpers');
$expect(str_contains($join, '$joinRole') && preg_match('/serviceMode_projectorOrgBranding\(\s*\$db,\s*\$sess,\s*\$joinRole,\s*\$channel,\s*\$token/', $join) === 1,
    "service_join hands the helper the session's own row, the cleaned role, this channel and the minted token");
$expect(preg_match('/\$body\[[\'"](org|orgId|orgName|orgLogo|organisation)/i', $join) === 0,
    'service_join never reads an organisation from the request body (never accept an organisation from the TV)');

$fn = [];
preg_match('/function serviceMode_projectorOrgBranding\(.*?\n}\n/s', $sm, $fn);
$body = $fn[0] ?? '';
$expect($body !== '', 'found serviceMode_projectorOrgBranding()');
$posOrg  = strpos($body, 'serviceMode_projectorBrandingOrgId(');
$posLic  = strpos($body, 'contentAccessPresenceHoldsCcli(');
$posName = strpos($body, 'SELECT Name FROM tblOrganisations');
$posLogo = strpos($body, 'orgLogoListForOrg(');
$expect($posOrg !== false && $posLic !== false && $posName !== false && $posLogo !== false
    && $posOrg < $posLic && $posLic < $posName && $posLic < $posLogo,
    'the gates run in order: org/role/channel, then the licence core, and only then the name and logo are read');
$expect(str_contains($body, 'IsActive = 1'), 'an inactive organisation gets nothing');
$expect(!preg_match('/SELECT[^;]*FROM\s+tblOrganisationLogos/i', $sm), 'logo rows are read only through orgLogoListForOrg(), never a second query');
$expect(!str_contains($sm . $body, 'ContentOriginal'), 'the original upload column is never read');
$expect(str_contains($sm, "ihymnsOrgLogoResolveThemedAsset("), 'the one themed resolver is used');

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " of $checks check(s):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "OK: TV projector church logo — $checks checks passed. NOT RUN: the licensed-church positive path and the unlicensed-church negative path against real rows (no MySQL here).\n";
exit(0);
