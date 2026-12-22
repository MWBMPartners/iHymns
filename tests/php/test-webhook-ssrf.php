<?php

declare(strict_types=1);

/**
 * iHymns — Webhook SSRF public-IP truth table (#1909, moved onto the shared check in #2111)
 *
 * ELI5: proves that the check deciding whether a webhook may be sent to an address
 * only ever says "yes" to a real public-internet address — and "no" to anything
 * inside our own network, the cloud metadata service, or a private address
 * disguised as an IPv6 one.
 *
 * DETAIL:
 * Until #2111 this file tested `webhookIpIsPublic()`, a private copy of the
 * address check that lived in includes/webhooks.php. That copy has been deleted;
 * webhooks now use the ONE shared check in includes/network_guard.php (rule #49).
 * Every row below is the SAME row the old copy had to pass, now asked of the
 * shared `ihymnsAddressIsPrivate()` — so nothing the webhook copy refused can
 * quietly become allowed. Section 7 then checks the webhook wrapper,
 * `webhookCheckTargetHost()`, end to end with literal-address hosts (no DNS).
 *
 * `::ffff:8.8.8.8` (public, in IPv6 clothing) is judged by the IPv4 address inside it, so it
 * stays PUBLIC on every PHP version (the shared check does not depend on how PHP's own
 * filter treats the IPv6 spelling).
 *
 *   php tests/php/test-webhook-ssrf.php
 *
 * Exit status 0 = all pass, 1 = at least one failure.
 * @link https://datatracker.ietf.org/doc/html/rfc1918
 * @link https://datatracker.ietf.org/doc/html/rfc6598 (CGNAT 100.64/10)
 */

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? "  PASS  " : "  FAIL  ") . $label . "\n";
    if (!$cond) { $failures++; }
}

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/webhooks.php';   /* also loads network_guard.php */
require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/webhook_admin.php';

/* "Is this address one a webhook may be sent to?" — the question the old
   webhookIpIsPublic() answered, now asked of the shared check. */
function hookMayDial(string $ip): bool
{
    return !ihymnsAddressIsPrivate($ip);
}

echo "1 — public addresses ARE public (allowed to dial)\n";
foreach (['8.8.8.8', '1.1.1.1', '13.107.42.14', '93.184.216.34',
          '2606:2800:220:1:248:1893:25c8:1946', '2001:4860:4860::8888'] as $ip) {
    check("public: $ip", hookMayDial($ip) === true);
}

echo "\n2 — IPv4 private / reserved ranges are REFUSED\n";
$privateV4 = [
    '0.0.0.0'          => '0.0.0.0/8',
    '0.1.2.3'          => '0/8 interior',
    '10.0.0.1'         => '10/8 RFC1918',
    '10.255.255.255'   => '10/8 top',
    '100.64.0.1'       => '100.64/10 CGNAT low',
    '100.127.255.254'  => '100.64/10 CGNAT high',
    '127.0.0.1'        => '127/8 loopback',
    '169.254.169.254'  => '169.254/16 cloud metadata',
    '169.254.0.1'      => '169.254/16 link-local',
    '172.16.0.1'       => '172.16/12 low',
    '172.31.255.254'   => '172.16/12 high',
    '192.168.1.1'      => '192.168/16 RFC1918',
    '224.0.0.1'        => '224/4 multicast',
    '239.255.255.255'  => '224/4 multicast top',
    '240.0.0.1'        => '240/4 reserved',
    '255.255.255.255'  => '240/4 broadcast',
];
foreach ($privateV4 as $ip => $why) {
    check("refuse $ip ($why)", hookMayDial($ip) === false);
}

echo "\n3 — 100.63.x and 100.128.x are OUTSIDE CGNAT (public — proves the /10 bound is exact)\n";
check('100.63.0.1 is public (below 100.64/10)', hookMayDial('100.63.0.1') === true);
check('100.128.0.1 is public (above 100.64/10)', hookMayDial('100.128.0.1') === true);
check('172.15.0.1 is public (below 172.16/12)', hookMayDial('172.15.0.1') === true);
check('172.32.0.1 is public (above 172.16/12)', hookMayDial('172.32.0.1') === true);

echo "\n4 — IPv6 special ranges are REFUSED\n";
$privateV6 = [
    '::'                  => 'unspecified',
    '::1'                 => 'loopback',
    'fe80::1'             => 'fe80::/10 link-local',
    'febf::1'             => 'fe80::/10 top',
    'fc00::1'             => 'fc00::/7 ULA',
    'fdff::1'             => 'fc00::/7 ULA top',
    'ff02::1'             => 'ff00::/8 multicast',
];
foreach ($privateV6 as $ip => $why) {
    check("refuse $ip ($why)", hookMayDial($ip) === false);
}

echo "\n5 — IPv4-mapped IPv6 is judged as the embedded v4 (the disguise attack)\n";
check('::ffff:10.0.0.1 refused (private v4 in v6 clothing)', hookMayDial('::ffff:10.0.0.1') === false);
check('::ffff:169.254.169.254 refused (metadata in v6 clothing)', hookMayDial('::ffff:169.254.169.254') === false);
check('::ffff:127.0.0.1 refused (loopback in v6 clothing)', hookMayDial('::ffff:127.0.0.1') === false);
check('::ffff:8.8.8.8 is public (public v4 in v6 clothing)', hookMayDial('::ffff:8.8.8.8') === true);

echo "\n5b — OTHER embedded-IPv4 IPv6 transition forms (#1909 review: NAT64 / 6to4 /\n";
echo "     IPv4-compatible) must be judged by their embedded v4, not passed blind\n";
/* NAT64 well-known prefix 64:ff9b::/96 — a DNS64/NAT64 gateway rewrites these to
   the embedded v4, so a private/metadata embed must be refused. */
check('64:ff9b::a9fe:a9fe refused (NAT64 embedding 169.254.169.254 metadata)', hookMayDial('64:ff9b::a9fe:a9fe') === false);
check('64:ff9b::a00:1 refused (NAT64 embedding 10.0.0.1)', hookMayDial('64:ff9b::a00:1') === false);
check('64:ff9b::808:808 is public (NAT64 embedding 8.8.8.8)', hookMayDial('64:ff9b::808:808') === true);
/* 6to4 2002::/16 — embedded v4 in bytes 2..5. */
check('2002:a00:1:: refused (6to4 embedding 10.0.0.1)', hookMayDial('2002:a00:1::') === false);
check('2002:a9fe:a9fe:: refused (6to4 embedding 169.254.169.254)', hookMayDial('2002:a9fe:a9fe::') === false);
check('2002:808:808:: is public (6to4 embedding 8.8.8.8)', hookMayDial('2002:808:808::') === true);
/* Deprecated IPv4-compatible ::/96. */
check('::10.0.0.1 refused (IPv4-compatible embedding 10.0.0.1)', hookMayDial('::10.0.0.1') === false);
check('::169.254.169.254 refused (IPv4-compatible embedding metadata)', hookMayDial('::169.254.169.254') === false);

echo "\n6 — non-IP garbage never reads as public\n";
foreach (['', 'not-an-ip', '999.1.1.1', 'example.com', '10.0.0.1/8', ' 8.8.8.8 '] as $junk) {
    check("garbage refused: '" . $junk . "'", hookMayDial($junk) === false);
}

echo "\n7 — the webhook wrapper, end to end, with hosts that need no DNS lookup (#2111)\n";
/* ELI5: the wrapper must refuse what the shared check refuses, refuse unusual
   host spellings it could never deliver to before, and hand back the address it
   checked so the sender connects to exactly that address. */
$w = static fn(string $h, bool $carve = false): array => webhookCheckTargetHost($h, $carve);
check('8.8.8.8 is allowed, and the address handed back is 8.8.8.8', $w('8.8.8.8') === ['err' => '', 'ip' => '8.8.8.8']);
check('10.0.0.1 is refused as private', $w('10.0.0.1')['err'] === 'private_ip');
check('169.254.169.254 (cloud metadata) is refused as private', $w('169.254.169.254')['err'] === 'private_ip');
check('100.64.0.1 (carrier-grade NAT) is refused as private', $w('100.64.0.1')['err'] === 'private_ip');
check('a bare ::1 is refused as private', $w('::1')['err'] === 'private_ip');
check('a percent-encoded 127.0.0.1 (%31%32%37.0.0.1) is refused', $w('%31%32%37.0.0.1')['err'] === 'private_ip');
check('a percent-encoded localhost (loc%61lhost) is refused', $w('loc%61lhost')['err'] === 'private_ip');
check('a bracketed IPv6 host ([::1]) is refused as an unusual spelling', $w('[::1]')['err'] === 'host_form');
check('a bracketed PUBLIC IPv6 host is still refused, as it was before #2111', $w('[2001:4860:4860::8888]')['err'] === 'host_form');
check('a one-long-number host for 127.0.0.1 (2130706433) is refused', $w('2130706433')['err'] === 'host_form');
check('a one-long-number host for 8.8.8.8 (134744072) is refused, as it was in practice before', $w('134744072')['err'] === 'host_form');
check('a hex host for 127.0.0.1 (0x7f000001) is refused', $w('0x7f000001')['err'] === 'host_form');
check('a name that cannot exist is refused (no address to connect to)', $w('this-host-does-not-exist-ihymns-test.invalid')['err'] === 'dns_fail');
check('an empty host is refused (no address to connect to)', $w('')['err'] === 'dns_fail');
check('loopback carve-out ON: 127.0.0.1 is allowed and handed back', $w('127.0.0.1', true) === ['err' => '', 'ip' => '127.0.0.1']);
check('loopback carve-out OFF: 127.0.0.1 is refused', $w('127.0.0.1', false)['err'] === 'private_ip');

echo "\n8 — saving a webhook refuses a private address (the real save check; it makes no connection)\n";
foreach (['https://10.0.0.1/hook', 'https://169.254.169.254/hook', 'https://127.0.0.1/hook', 'https://[::1]/hook'] as $url) {
    check("save refuses: $url", webhookValidateTargetUrl($url)['ok'] === false);
}
check('save accepts an ordinary public address', webhookValidateTargetUrl('https://8.8.8.8/hook')['ok'] === true);

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "FAILED: {$failures} SSRF truth-table assertion(s) failed.\n");
    exit(1);
}
echo "All webhook-ssrf assertions passed.\n";
exit(0);
