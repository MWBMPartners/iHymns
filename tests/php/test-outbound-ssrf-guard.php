<?php

declare(strict_types=1);

/**
 * iHymns — Outbound-host SSRF guard standing test (security audit finding
 * L-2, 2026-08-30)
 * ============================================================================
 *
 * ELI5
 * ----
 * `includes/cuercode_client.php` and `includes/intapps_client.php` each dial
 * an admin-configured base URL. Before this fix, "https://" was ALWAYS
 * allowed regardless of WHERE the host actually resolved — an admin (or a
 * compromised admin account, or a typo) could point either client at the
 * cloud-metadata address (169.254.169.254), a loopback admin panel, or an
 * internal 10.x host, and the client would happily dial it. This file is the
 * standing proof that both resolvers now refuse a private/reserved host
 * UNLESS the SAME knob that already unlocks the local-test loopback
 * carve-out is on, that the shared `ihymnsHostResolvesPrivate()` core (never
 * a THIRD hand-copied private-range check) is what both call, and that the
 * `manage/configuration.php` save handlers surface a heads-up when an admin
 * saves a base URL that resolves to one.
 *
 * Since #2111 it also (e) reads every PHP file under appWeb/ and fails if any
 * file other than network_guard.php carries its own private-address check
 * (a short, count-exact list of files with a written reason is allowed), and
 * (f) checks that the webhook sender uses the shared check and connects to an
 * address that check approved. Section (e) exists because the webhook sender
 * had its own copy for months while this file, which only looked at a typed
 * list of three clients, stayed green.
 *
 * MUTATION-TESTING PROTOCOL (rule #34)
 * -------------------------------------
 * Structural assertions are proven able to fail by re-running them against a
 * MUTATED COPY of the real source (a temp file, string-replaced from the
 * real content — NEVER the tracked source itself). The functional truth
 * table for `ihymnsHostResolvesPrivate()` is proven the same way but run in
 * an ISOLATED subprocess (this process already loaded the real function; a
 * second definition with the same name would fatal) — mirrors
 * tests/php/test-gating-wizard.php's own precedent for its (f)/(g) truth
 * tables.
 *
 * NETWORK NOTE (corrected three times on 2026-09-14). It first said every case uses a
 * literal IP address, so nothing ever does a DNS lookup. After the third review it
 * said the ordinary run does no lookup. The fourth and fifth reviews logged every
 * lookup, on macOS and on Linux, and showed what was still missing. What is true:
 * - Most truth-table rows use literal IP addresses, which skip DNS entirely, or
 *   text containing "%", which the guard refuses before any lookup.
 * - Some cases DO look a name up, on purpose. (a8) uses a name that cannot exist.
 *   (b4) and (b8) resolve real public service names through the two clients. The
 *   (a-F1a), (a-F1b) and "%" proofs take a protection away, so the guard then looks
 *   up text that should not resolve. Before the (a-F1b) proof, the file also asks the
 *   machine's own resolver about "0x7f000001", to decide whether that proof can run
 *   at all (macOS turns it into an address, so there the proof is skipped).
 * - None of the results depend on having a network. The fourth review ran the whole
 *   file on PHP 8.3 and 8.4 with networking switched off (93 passed) as well as on.
 *   Offline, (b4) and (b8) still pass because a name that cannot be resolved is
 *   treated as "not private" (see (a8)).
 * - WHAT COULD STILL BREAK IT: a resolver that answers EVERY name (a DNS search
 *   domain with a wildcard record) could give a name that should not exist an
 *   address. That could change (a8) or any of the proofs above on a correct tree.
 *   Not seen, and not tested. (This first named only the "%" proofs.)
 *
 * @see appWeb/public_html/includes/network_guard.php     ihymnsHostResolvesPrivate() — the shared core
 * @see appWeb/public_html/includes/cuercode_client.php    _cuercodeResolveUrl() — a caller
 * @see appWeb/public_html/includes/intapps_client.php     _intappsResolveUrl() — a caller
 * @see appWeb/public_html/manage/configuration.php        save_cuercode / save_intappsapi — the resolve-and-warn callers
 *
 *   php tests/php/test-outbound-ssrf-guard.php
 *
 * Exit status 0 = clean, 1 = at least one assertion or mutation self-test failed.
 */

$repo           = dirname(__DIR__, 2);
$guardFile      = $repo . '/appWeb/public_html/includes/network_guard.php';
$cuercodeFile   = $repo . '/appWeb/public_html/includes/cuercode_client.php';
$intappsFile    = $repo . '/appWeb/public_html/includes/intapps_client.php';
$iaFile         = $repo . '/appWeb/public_html/includes/ia_client.php';   /* L-2 follow-up — same SSRF gap, same shared fix */
$configFile     = $repo . '/appWeb/public_html/manage/configuration.php';
$phpBin         = PHP_BINARY ?: 'php';

$passed = 0;
$failed = 0;

function ok(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}\n"; }
}

function osgStripComments(string $src): string
{
    return (string)preg_replace_callback(
        '#/\*.*?\*/#s',
        static fn(array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
        $src
    );
}

/** Run a small PHP snippet in an isolated subprocess with `require $file;`
 *  prepended (mirrors test-gating-wizard.php's gwRunIsolated()). */
function osgRunIsolated(string $phpBin, string $requireFile, string $snippet): array
{
    $code = 'require ' . var_export($requireFile, true) . '; ' . $snippet;
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([$phpBin, '-r', $code], $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['code' => -1, 'stdout' => '', 'stderr' => 'could not spawn subprocess'];
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return ['code' => $exit, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

/** Write $mutatedSrc as a throwaway SIBLING of $sameDirAs (never the tracked
 *  file itself) so its own __DIR__-relative requires still resolve — mirrors
 *  test-gating-wizard.php's gwWithMutatedSiblingFile(). */
function osgWithMutatedSiblingFile(string $mutatedSrc, string $sameDirAs, callable $fn): mixed
{
    $dir = dirname($sameDirAs);
    $tmp = $dir . DIRECTORY_SEPARATOR . 'zz_ihymns_osg_mutant_' . bin2hex(random_bytes(6)) . '.php';
    file_put_contents($tmp, $mutatedSrc);
    try {
        return $fn($tmp);
    } finally {
        @unlink($tmp);
    }
}

echo "\nOutbound-host SSRF guard — standing test (security audit L-2)\n\n";

/* =========================================================================
 * (a) FUNCTIONAL truth table — ihymnsHostResolvesPrivate(). Loaded directly
 * (side-effect-free to require, per its own doc-block).
 * ========================================================================= */
require $guardFile;

ok('(a1) loopback IPv4 (127.0.0.1) is private', ihymnsHostResolvesPrivate('127.0.0.1'));
ok('(a2) loopback IPv6 (::1) is private', ihymnsHostResolvesPrivate('::1'));
ok('(a3) RFC1918 10.x is private', ihymnsHostResolvesPrivate('10.0.0.5'));
ok('(a4) RFC1918 192.168.x is private', ihymnsHostResolvesPrivate('192.168.1.1'));
ok('(a5) RFC1918 172.16-31.x is private', ihymnsHostResolvesPrivate('172.20.3.4'));
ok('(a6) the cloud-metadata link-local address 169.254.169.254 is private',
    ihymnsHostResolvesPrivate('169.254.169.254'));
ok('(a7) a real public IP (8.8.8.8) is NOT private', !ihymnsHostResolvesPrivate('8.8.8.8'));
ok('(a8) an unresolvable hostname is refused by the yes/no answer (fails CLOSED since the #2111 review follow-up)',
    ihymnsHostResolvesPrivate('this-host-does-not-exist-ihymns-test.invalid'));
ok('(a9) an empty host is NOT private (nothing to resolve)', !ihymnsHostResolvesPrivate(''));

$guardSrc = (string)file_get_contents($guardFile);

/* MUTATION: invert the filter_var() flags in a mutated copy (in an ISOLATED
 * subprocess — this process already has ihymnsHostResolvesPrivate() loaded)
 * -> the SAME loopback case must flip from private to NOT private. */
$mutatedGuardInverted = str_replace(
    'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE',
    '0 /* MUTATED: private/reserved flags removed */',
    $guardSrc
);
ok('MUTATION setup sanity (a): the filter-flag replacement actually matched real source',
    $mutatedGuardInverted !== $guardSrc);
osgWithMutatedSiblingFile($mutatedGuardInverted, $guardFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp, "var_export(ihymnsHostResolvesPrivate('127.0.0.1'));");
    ok('MUTATION PROOF (a): removing the private/reserved filter flags makes 127.0.0.1 read as NOT private',
        $result['code'] === 0 && trim($result['stdout']) === 'false');
});

/* =========================================================================
 * (a-F1) FUNCTIONAL truth table — CORRECTNESS-REVIEW FINDING F-1 (2026-08-30).
 * parse_url() hands back an IPv6 literal host WITH its brackets attached
 * (`[::1]`), which `filter_var(..., FILTER_VALIDATE_IP)` rejects outright —
 * before the fix, that meant the guard's own "unresolvable host = not
 * private" fallback (see (a8) above) silently swallowed EVERY bracketed
 * private/reserved IPv6 literal. A numeric IPv4 literal (`0x7f000001`,
 * `2130706433` — both mean 127.0.0.1) hit the identical gap: `filter_var()`
 * only recognises the dotted-quad shape. See network_guard.php's own F-1
 * doc-block (top of file) for the full mechanism.
 * ========================================================================= */
ok('(a10) bracketed IPv6 loopback [::1] is private (was the confirmed bypass)',
    ihymnsHostResolvesPrivate('[::1]'));
ok('(a11) bare IPv6 loopback ::1 is private (unchanged — sanity twin of a10)',
    ihymnsHostResolvesPrivate('::1'));
ok('(a12) bracketed unique-local [fd00::1] is private',
    ihymnsHostResolvesPrivate('[fd00::1]'));
ok('(a13) bracketed unique-local [fd00:ec2::254] (an IPv6-metadata-shaped address) is private',
    ihymnsHostResolvesPrivate('[fd00:ec2::254]'));
ok('(a14) bracketed IPv4-mapped IPv6 loopback [::ffff:127.0.0.1] is private',
    ihymnsHostResolvesPrivate('[::ffff:127.0.0.1]'));
ok('(a15) hex numeric IPv4 loopback literal 0x7f000001 is private',
    ihymnsHostResolvesPrivate('0x7f000001'));
ok('(a16) decimal numeric IPv4 loopback literal 2130706433 is private',
    ihymnsHostResolvesPrivate('2130706433'));
ok('(a17) a genuine public IPv6 literal, bracketed, is NOT private ([2001:4860:4860::8888])',
    !ihymnsHostResolvesPrivate('[2001:4860:4860::8888]'));
ok('(a18) a genuine public IPv4 literal is NOT private (93.184.216.34)',
    !ihymnsHostResolvesPrivate('93.184.216.34'));

/* PHP 8.6 makes hexdec() print a notice when a number is too big to convert
 * exactly. A host like 0xffffffffffffffffffff (20 digits) must give "not a
 * numeric IPv4" (null) WITHOUT any notice, and leading zeros must not count
 * toward the length. A temporary error handler records anything PHP complains
 * about while the calls run. */
$a2086notices = [];
set_error_handler(static function (int $no, string $str) use (&$a2086notices): bool {
    $a2086notices[] = $str;
    return true;
});
$a2086huge  = _ihymnsNumericIpv4ToDotted('0x' . str_repeat('f', 20));
$a2086zeros = _ihymnsNumericIpv4ToDotted('0x' . str_repeat('0', 20) . '7f000001');
restore_error_handler();
ok('(a-2086-1) an over-long 0x… host gives null, not a guess', $a2086huge === null);
ok('(a-2086-2) the over-long 0x… host raised no PHP notice or deprecation', $a2086notices === []);
ok('(a-2086-3) leading zeros do not count toward the length limit (still 127.0.0.1)', $a2086zeros === '127.0.0.1');

/* #2111 — ranges PHP's own filter misses. Added 2026-09-14 after an independent
 * review showed the earlier fix for these had NO test that could fail: deleting it
 * left this whole file green. Boundaries are tested on both sides, and each IPv6
 * form that hides an IPv4 address is tested with a private AND a public hidden
 * address, so the check cannot pass by simply refusing everything in the prefix. */
/* #2229 — ranges that are never a real public destination. */
foreach (['::ffff:0:a00:1', '64:ff9b:1::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '2001:db8::1', '2001:2::1',
          '192.0.2.5', '198.51.100.1', '203.0.113.9', '198.18.0.1', '198.19.255.254'] as $_i2229) {
    ok("(a-2229) $_i2229 is private", ihymnsHostResolvesPrivate($_i2229));
}
foreach (['::ffff:0:808:808', '2001:4860:4860::8888', '198.20.0.1', '8.8.8.8'] as $_p2229) {
    ok("(a-2229) $_p2229 is still public", !ihymnsHostResolvesPrivate($_p2229));
}
ok('(a-2111-mapped-1) IPv4-mapped public (::ffff:8.8.8.8) is NOT private on any PHP version (8.6 filter refuses the whole block)', !ihymnsHostResolvesPrivate('::ffff:8.8.8.8'));
ok('(a-2111-mapped-2) IPv4-mapped private (::ffff:10.0.0.1) is still private', ihymnsHostResolvesPrivate('::ffff:10.0.0.1'));
ok('(a-2111-1) carrier-grade NAT 100.64.0.1 is private', ihymnsHostResolvesPrivate('100.64.0.1'));
ok('(a-2111-2) the top of carrier-grade NAT, 100.127.255.254, is private', ihymnsHostResolvesPrivate('100.127.255.254'));
ok('(a-2111-3) just below carrier-grade NAT, 100.63.255.255, is NOT private', !ihymnsHostResolvesPrivate('100.63.255.255'));
ok('(a-2111-4) just above carrier-grade NAT, 100.128.0.1, is NOT private', !ihymnsHostResolvesPrivate('100.128.0.1'));
ok('(a-2111-5) IPv4 multicast 224.0.0.1 is private', ihymnsHostResolvesPrivate('224.0.0.1'));
ok('(a-2111-6) the top of IPv4 multicast, 239.255.255.255, is private', ihymnsHostResolvesPrivate('239.255.255.255'));
ok('(a-2111-7) IPv6 multicast ff02::1 is private', ihymnsHostResolvesPrivate('ff02::1'));
ok('(a-2111-8) NAT64 hiding the cloud-metadata address (64:ff9b::a9fe:a9fe) is private', ihymnsHostResolvesPrivate('64:ff9b::a9fe:a9fe'));
ok('(a-2111-9) NAT64 hiding a public address (64:ff9b::808:808) is NOT private', !ihymnsHostResolvesPrivate('64:ff9b::808:808'));
ok('(a-2111-10) 6to4 hiding the cloud-metadata address (2002:a9fe:a9fe::1) is private', ihymnsHostResolvesPrivate('2002:a9fe:a9fe::1'));
ok('(a-2111-11) 6to4 hiding a public address (2002:808:808::1) is NOT private', !ihymnsHostResolvesPrivate('2002:808:808::1'));
ok('(a-2111-12) the old IPv4-compatible form hiding 10.0.0.1 (::a00:1) is private', ihymnsHostResolvesPrivate('::a00:1'));

/* Added after the second review (2026-09-14), which broke the code in ways the cases
 * above did NOT notice:
 *   - reading 6to4's hidden address from the wrong bytes passed, because both 6to4
 *     cases above use repeating bytes (a9fe:a9fe, 808:808) — a shifted read lands on
 *     the same kind of address. These use bytes that differ, so a shifted read does not.
 *   - removing the hidden-address check for carrier-grade NAT and multicast passed,
 *     because nothing hid one of those. These do.
 *   - an IPv6 zone id ("%interface") got past the whole check, and curl connected. */
ok('(a-2111-13) 6to4 hiding 192.168.1.1 with non-repeating bytes (2002:c0a8:101::1) is private', ihymnsHostResolvesPrivate('2002:c0a8:101::1'));
ok('(a-2111-14) 6to4 hiding 8.8.4.4 with non-repeating bytes (2002:808:404::1) is NOT private', !ihymnsHostResolvesPrivate('2002:808:404::1'));
ok('(a-2111-15) NAT64 hiding carrier-grade NAT 100.64.0.1 (64:ff9b::6440:1) is private', ihymnsHostResolvesPrivate('64:ff9b::6440:1'));
ok('(a-2111-16) 6to4 hiding IPv4 multicast 224.0.0.1 (2002:e000:1::1) is private', ihymnsHostResolvesPrivate('2002:e000:1::1'));
ok('(a-2111-17) loopback with a URL-encoded zone id ([::1%25lo0]) is private', ihymnsHostResolvesPrivate('[::1%25lo0]'));
ok('(a-2111-18) link-local with a raw zone id (fe80::1%en0) is private', ihymnsHostResolvesPrivate('fe80::1%en0'));
ok('(a-2111-19) NAT64 cloud-metadata address with a zone id (64:ff9b::a9fe:a9fe%eth0) is private', ihymnsHostResolvesPrivate('64:ff9b::a9fe:a9fe%eth0'));

/* Added after the third review (2026-09-14), extended after the fourth. Refusing any
 * "%" also closes a route that has nothing to do with zone ids: curl decodes a
 * percent-encoded host NAME, so each spelling below reaches loopback, and reviews proved
 * curl connected through them. Without these rows, "tidying" the refusal down to real
 * zone ids only left every address row green and reopened the route.
 *
 * WHY FOUR ROWS, with the "%" in different places. The first two rows alone did not
 * stop two plausible narrowings (fourth review): a search that starts at the second
 * character still finds one of the three "%" in (a-2111-20), and a check of only the
 * first dot-separated part still finds the "%" in (a-2111-21). So:
 *   (a-2111-22) has ONE "%", and it is the very first character;
 *   (a-2111-23) has a "%" only in a LATER dot-separated part.
 * Do not merge these into fewer rows. */
ok('(a-2111-20) a percent-encoded 127.0.0.1 (%31%32%37.0.0.1) is private', ihymnsHostResolvesPrivate('%31%32%37.0.0.1'));
ok('(a-2111-21) a percent-encoded localhost (loc%61lhost) is private', ihymnsHostResolvesPrivate('loc%61lhost'));
ok('(a-2111-22) 127.0.0.1 whose only "%" is the first character (%3127.0.0.1) is private', ihymnsHostResolvesPrivate('%3127.0.0.1'));
ok('(a-2111-23) 127.0.0.1 with only its last part percent-encoded (127.0.0.%31) is private', ihymnsHostResolvesPrivate('127.0.0.%31'));

/* (a-2111-24) GENERATED rows, added after a fifth review. That review found two more
 * narrowings the four rows above did not catch — checking only the first or last
 * dot-separated part (misses "127.%30.0.1"), and refusing only escapes written in
 * lower-case hex (misses "%2E") — and curl reached loopback through both.
 *
 * ELI5: instead of guessing which spellings to test, write every one-character spelling.
 *
 * Hand-picking one more row after each review was not converging: three reviews in a
 * row each found a spelling the rows missed. So these rows take two loopback spellings
 * and percent-encode ONE character at a time, in lower- and upper-case hex. A narrowing
 * that depends on where the "%" sits, or on the letter case of the escape, now misses
 * at least one of them. What these rows still cannot see: other loopback forms written
 * with escapes (for example "127.1" or "0x7f000001"), and spellings with several
 * escapes placed in particular ways. The hand-written rows above cover some of those,
 * not all. */
$osgEncodedLoopbacks = [];
foreach (['127.0.0.1', 'localhost'] as $osgPlain) {
    for ($i = 0, $n = strlen($osgPlain); $i < $n; $i++) {
        foreach (['%%%02x', '%%%02X'] as $osgHexFormat) {            // "%%" is a literal "%" in sprintf
            $osgEncodedLoopbacks[] = substr($osgPlain, 0, $i)
                . sprintf($osgHexFormat, ord($osgPlain[$i]))
                . substr($osgPlain, $i + 1);
        }
    }
}
$osgEncodedLoopbacks = array_values(array_unique($osgEncodedLoopbacks));   // digits have no letter case, so some repeat
ok('(a-2111-24) setup sanity: 25 distinct one-character spellings were generated (12 of 127.0.0.1, 13 of localhost)',
    count($osgEncodedLoopbacks) === 25);
foreach ($osgEncodedLoopbacks as $osgSpelling) {
    ok("(a-2111-24) a loopback spelling with one character percent-encoded ({$osgSpelling}) is private",
        ihymnsHostResolvesPrivate($osgSpelling));
}

/* MUTATION (#2111, zone ids): remove the zone-id refusal from a copy of the guard.
 * Loopback-with-a-zone-id must then come back NOT private, proving (a-2111-17) is
 * held up by that refusal and not by something else that happens to be true. */
$mutatedNoZoneRefusal = str_replace(
    "if (strpos(\$host, '%') !== false) {",
    'if (false) { /* MUTATED: zone-id refusal removed */',
    $guardSrc
);
ok('MUTATION setup sanity (a-2111-zone): the zone-id refusal was found in real source',
    $mutatedNoZoneRefusal !== $guardSrc);
osgWithMutatedSiblingFile($mutatedNoZoneRefusal, $guardFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp, "var_export(ihymnsHostCheck('[::1%25lo0]')['private']);");
    ok('MUTATION PROOF (a-2111-zone): without the zone-id refusal, [::1%25lo0] reads as NOT private',
        $result['code'] === 0 && trim($result['stdout']) === 'false');
});

/* MUTATION (third review, 2026-09-14): narrow the refusal to "a % after the first
 * character" — the classic strpos() slip of writing "> 0" instead of "!== false".
 * Every zone-id row stays green under that change, because a zone id never starts
 * with "%". Only the rows whose "%" is the very first character notice — (a-2111-20)
 * and (a-2111-22). This proves the truth table can see that narrowing at all. */
$mutatedNarrowedRefusal = str_replace(
    "if (strpos(\$host, '%') !== false) {",
    "if (strpos(\$host, '%') > 0) { /* MUTATED: refusal narrowed */",
    $guardSrc
);
ok('MUTATION setup sanity (a-2111-narrow): the refusal was found in real source',
    $mutatedNarrowedRefusal !== $guardSrc);
osgWithMutatedSiblingFile($mutatedNarrowedRefusal, $guardFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp,
        "var_export([ihymnsHostCheck('%31%32%37.0.0.1')['private'], ihymnsHostCheck('[::1%25lo0]')['private']]);");
    $got = preg_replace('/\s+/', '', $result['stdout']);
    ok('MUTATION PROOF (a-2111-narrow): with the refusal narrowed, %31%32%37.0.0.1 reads as NOT private while the zone id is still refused',
        $result['code'] === 0 && $got === 'array(0=>false,1=>true,)');
});

/* MUTATION (#2111): take the extra-ranges check out of a copy of the guard and
 * confirm the cases above flip. Without this, deleting the fix would leave every
 * line of this file green — which is exactly what the review found. */
$mutatedNoExtraRanges = str_replace(
    'if (_ihymnsAddressFilterVarMisses($candidate)) {',
    'if (false) { /* MUTATED: extra-ranges check removed */',
    $guardSrc
);
ok('MUTATION setup sanity (a-2111): the extra-ranges call was found in real source',
    $mutatedNoExtraRanges !== $guardSrc);
osgWithMutatedSiblingFile($mutatedNoExtraRanges, $guardFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp,
        "echo json_encode([ihymnsHostResolvesPrivate('100.64.0.1'), ihymnsHostResolvesPrivate('ff02::1'), ihymnsHostResolvesPrivate('64:ff9b::a9fe:a9fe')]);");
    ok('MUTATION PROOF (a-2111): without the extra-ranges check, carrier-grade NAT, IPv6 multicast and NAT64 all read as NOT private',
        $result['code'] === 0 && trim($result['stdout']) === '[false,false,false]');
});

/* (a19)-(a20) test the internal decode helper DIRECTLY, not end-to-end
 * through ihymnsHostResolvesPrivate() — because for these two specific
 * inputs the OS's own resolver (glibc's gethostbynamel(), reached by
 * ihymnsHostResolvesPrivate()'s DNS-fallback branch once this helper
 * declines) may ITSELF apply a BSD inet_aton-style parse to a leading-zero
 * or oversized numeric string (verified during this fix: on this Linux/
 * glibc test host, gethostbynamel('0177') resolves it as octal to
 * 0.0.0.127, which happens to also be reserved, and gethostbynamel(
 * '4294967296') correctly fails). That OS-level behaviour is a platform
 * quirk this file has no control over and must not assert on; what THIS
 * file's fix owns is only that _ihymnsNumericIpv4ToDotted() itself declines
 * to guess at either shape rather than silently misclassifying — see that
 * function's own doc-block for why. */
ok('(a19) _ihymnsNumericIpv4ToDotted() declines an ambiguous leading-zero decimal string (0177 — traditionally octal)',
    _ihymnsNumericIpv4ToDotted('0177') === null);
ok('(a20) _ihymnsNumericIpv4ToDotted() declines a decimal literal past the 32-bit IPv4 range (4294967296)',
    _ihymnsNumericIpv4ToDotted('4294967296') === null);

/* MUTATION (F-1a): remove the bracket-strip call from a mutated copy of
 * network_guard.php -> the bracketed-loopback case (a10) must flip back to
 * NOT private (the exact pre-fix bypass), proving the assertion actually
 * depends on the fix rather than passing for an unrelated reason. */
$mutatedNoBracketStrip = str_replace(
    "\$host = ihymnsNormalizeHostLiteral(\$host);        /* F-1: [::1] -> ::1 before any classification */\n",
    '/* MUTATED: bracket-strip call removed */' . "\n",
    $guardSrc
);
ok('MUTATION setup sanity (a-F1a): the bracket-strip call removal actually matched real source',
    $mutatedNoBracketStrip !== $guardSrc);
osgWithMutatedSiblingFile($mutatedNoBracketStrip, $guardFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp, "var_export(ihymnsHostCheck('[::1]')['private']);");
    ok('MUTATION PROOF (a-F1a): removing the bracket-strip reproduces the exact F-1 bypass ([::1] reads as NOT private)',
        $result['code'] === 0 && trim($result['stdout']) === 'false');
});

/* MUTATION (F-1b): remove the numeric-IPv4 decode branch from a mutated copy
 * -> the hex-literal case (a15) must flip back to NOT private. */
$mutatedNoNumericIpv4 = str_replace(
    "elseif ((\$numericIp = _ihymnsNumericIpv4ToDotted(\$host)) !== null) {\n        \$ips[] = \$numericIp;                          /* F-1 SD-1: 0x7f000001 / 2130706433 -> 127.0.0.1 */\n    } else {",
    'elseif (false) { /* MUTATED: numeric-IPv4 decode removed */' . "\n    } else {",
    $guardSrc
);
ok('MUTATION setup sanity (a-F1b): the numeric-IPv4 decode removal actually matched real source',
    $mutatedNoNumericIpv4 !== $guardSrc);
/* This one proof cannot be run on every machine, and it is worth explaining
   why rather than letting somebody write it off as a "known failure".

   ELI5: the test works by deleting a safety check and confirming the danger
   comes back. On a Mac, the operating system quietly does that same safety
   check for us, so deleting ours changes nothing and the proof cannot show
   anything.

   In detail: `gethostbyname('0x7f000001')` returns '127.0.0.1' on macOS,
   because macOS's own name resolver understands that hexadecimal way of
   writing an address. On Linux it returns the text unchanged. Checked on
   2026-09-08 across three combinations, so this is the operating system and
   NOT the PHP version:

       PHP 8.5.10 on macOS    -> '127.0.0.1'
       PHP 8.5.10 on Debian   -> '0x7f000001'
       PHP 8.3.33 on Debian   -> '0x7f000001'

   So on a Mac the address is already recognised as private before our own
   decoding runs, the mutated copy still answers "private", and the proof
   reports a failure that says nothing about our code. The guard itself is
   perfectly correct on a Mac — the (a15) functional check above proves that
   independently, and it runs everywhere.

   CI runs on Linux, so the proof runs for real there, which is where it
   matters. Skipping it on a machine that cannot answer the question is not
   weakening the guard; reporting a red mark nobody can act on is what gets a
   guard deleted rather than fixed (rule #34). */
$osgResolverDecodesHex = (@gethostbyname('0x7f000001') === '127.0.0.1');
if ($osgResolverDecodesHex) {
    echo "  SKIP  MUTATION PROOF (a-F1b): this computer's name resolver decodes hex addresses "
       . "itself (gethostbyname('0x7f000001') = '127.0.0.1'), so deleting our own decoding "
       . "cannot change the answer. Runs for real on Linux, which is what CI uses.\n";
} else {
    osgWithMutatedSiblingFile($mutatedNoNumericIpv4, $guardFile, function (string $tmp) use ($phpBin) {
        $result = osgRunIsolated($phpBin, $tmp, "var_export(ihymnsHostCheck('0x7f000001')['private']);");
        ok('MUTATION PROOF (a-F1b): removing the numeric-IPv4 decode makes 0x7f000001 read as NOT private',
            $result['code'] === 0 && trim($result['stdout']) === 'false');
    });
}

/* =========================================================================
 * (b) FUNCTIONAL — both resolvers actually refuse a private host, and both
 * skip the check when their OWN loopback-allow flag is on (the documented
 * escape hatch, never widened to "any private host" — only the SAME carve-
 * out the pre-existing http+loopback branch already grants).
 * ========================================================================= */
require $cuercodeFile;
require $intappsFile;

ok('(b1) _cuercodeResolveUrl() refuses https to the cloud-metadata address',
    _cuercodeResolveUrl('https://169.254.169.254/', '/api/v1/generate', false) === null);
ok('(b2) _cuercodeResolveUrl() refuses https to a loopback IP',
    _cuercodeResolveUrl('https://127.0.0.1/', '/api/v1/generate', false) === null);
ok('(b3) _cuercodeResolveUrl() refuses https to an RFC1918 host',
    _cuercodeResolveUrl('https://10.1.2.3/', '/api/v1/generate', false) === null);
ok('(b4) _cuercodeResolveUrl() still allows a public https address (a literal IP: a name that cannot be looked up is now refused, #2111 follow-up)',
    _cuercodeResolveUrl('https://93.184.216.34', '/api/v1/generate', false) !== null);
ok('(b5) _cuercodeResolveUrl() allows the metadata-shaped address when the loopback-allow knob is ON '
    . '(the documented local/test escape hatch)',
    _cuercodeResolveUrl('https://169.254.169.254/', '/api/v1/generate', true) !== null);

ok('(b6) _intappsResolveUrl() refuses https to the cloud-metadata address',
    _intappsResolveUrl('https://169.254.169.254/', '/v1/status', false) === null);
ok('(b7) _intappsResolveUrl() refuses https to a loopback IP',
    _intappsResolveUrl('https://127.0.0.1/', '/v1/status', false) === null);
ok('(b8) _intappsResolveUrl() still allows a public https address (a literal IP: a name that cannot be looked up is now refused, #2111 follow-up)',
    _intappsResolveUrl('https://93.184.216.34', '/v1/status', false) !== null);
ok('(b9) _intappsResolveUrl() allows the metadata-shaped address when the loopback-allow knob is ON',
    _intappsResolveUrl('https://169.254.169.254/', '/v1/status', true) !== null);

/* Pre-existing behaviour must be completely unchanged (no widening, no
 * narrowing) for the cases this fix does NOT touch. */
ok('(b10) _cuercodeResolveUrl() still refuses a non-loopback http:// host (unchanged)',
    _cuercodeResolveUrl('http://evil.example.com', '/api/v1/generate', true) === null);
ok('(b11) _cuercodeResolveUrl() still allows http://127.0.0.1 when the knob is on (unchanged)',
    _cuercodeResolveUrl('http://127.0.0.1:8080', '/api/v1/generate', true) !== null);
ok('(b12) _intappsResolveUrl() still refuses a non-loopback http:// host (unchanged)',
    _intappsResolveUrl('http://evil.example.com', '/v1/status', true) === null);
ok('(b13) _intappsResolveUrl() still allows http://127.0.0.1 when the knob is on (unchanged)',
    _intappsResolveUrl('http://127.0.0.1:8124', '/v1/status', true) !== null);

/* =========================================================================
 * (b-F1) FUNCTIONAL — CORRECTNESS-REVIEW FINDING F-1: end-to-end, all three
 * resolvers now refuse a BRACKETED IPv6-literal host too (the confirmed
 * bypass — see (a10)-(a16) above for the classifier-level proof). Also
 * proves the bracket-strip doesn't break the ALLOWED case: an IPv6 loopback
 * with the knob on must still resolve to a curl-dialable, bracket-correct
 * URL (curl requires the brackets to disambiguate the literal's colons from
 * the `:port` separator) — a fix that stripped brackets from the DIALLED
 * URL, not just the classification copy, would build a malformed
 * `https://::1:8080/...` and this assertion would catch that too.
 * ========================================================================= */
require $iaFile;

ok('(b14) _cuercodeResolveUrl() refuses a bracketed IPv6 loopback [::1] (F-1 confirmed bypass)',
    _cuercodeResolveUrl('https://[::1]/', '/api/v1/generate', false) === null);
ok('(b15) _intappsResolveUrl() refuses a bracketed IPv6 metadata-shaped host [fd00:ec2::254] (F-1)',
    _intappsResolveUrl('https://[fd00:ec2::254]/', '/v1/status', false) === null);
ok('(b16) _iaResolveUrl() refuses a bracketed IPv6 loopback [::1] (F-1)',
    _iaResolveUrl('https://[::1]/', '/metadata/x', false) === null);
$b17 = _cuercodeResolveUrl('http://[::1]:8080/', CUERCODE_GENERATE_PATH, true);
ok('(b17) an ALLOWED bracketed IPv6 loopback still resolves to a bracket-correct, curl-dialable URL',
    is_array($b17) && str_contains((string)$b17[0], '[::1]:8080') && !str_contains((string)$b17[0], '://::1'));

/* =========================================================================
 * (c) STRUCTURAL — both resolvers call the SHARED core (never a fresh,
 * third hand-copied private-range check), and the call is gated behind
 * `!$allowLoopback` (never unconditional — that would defeat the local-test
 * carve-out the pre-existing http+loopback branch already grants).
 * ========================================================================= */
$cuercodeSrc = osgStripComments((string)file_get_contents($cuercodeFile));
$intappsSrc  = osgStripComments((string)file_get_contents($intappsFile));
$iaSrc       = osgStripComments((string)file_get_contents($iaFile));

ok('cuercode_client.php requires includes/network_guard.php',
    str_contains($cuercodeSrc, "'network_guard.php'"));
ok('intapps_client.php requires includes/network_guard.php',
    str_contains($intappsSrc, "'network_guard.php'"));
ok('ia_client.php requires includes/network_guard.php',
    str_contains($iaSrc, "'network_guard.php'"));
ok('_cuercodeResolveUrl() calls the SHARED ihymnsHostResolvesPrivate(), never a re-forked check',
    (bool)preg_match('/if\s*\(\s*!\$allowLoopback\s*&&\s*ihymnsHostResolvesPrivate\(\$hostForCheck\)\s*\)\s*\{\s*return\s+null;/', $cuercodeSrc));
ok('_intappsResolveUrl() calls the SHARED ihymnsHostResolvesPrivate(), never a re-forked check',
    (bool)preg_match('/if\s*\(\s*!\$allowLoopback\s*&&\s*ihymnsHostResolvesPrivate\(\$hostForCheck\)\s*\)\s*\{\s*return\s+null;/', $intappsSrc));
ok('_iaResolveUrl() calls the SHARED ihymnsHostResolvesPrivate(), never a re-forked check',
    (bool)preg_match('/if\s*\(\s*!\$allowLoopback\s*&&\s*ihymnsHostResolvesPrivate\(\$hostForCheck\)\s*\)\s*\{\s*return\s+null;/', $iaSrc));

/* No re-forked FILTER_FLAG_NO_PRIV_RANGE check anywhere in any client —
 * proves no file grew its OWN copy of the range-check logic instead of
 * delegating (rule #22). */
ok('cuercode_client.php has NO local FILTER_FLAG_NO_PRIV_RANGE (delegates, does not re-fork)',
    !str_contains($cuercodeSrc, 'FILTER_FLAG_NO_PRIV_RANGE'));
ok('intapps_client.php has NO local FILTER_FLAG_NO_PRIV_RANGE (delegates, does not re-fork)',
    !str_contains($intappsSrc, 'FILTER_FLAG_NO_PRIV_RANGE'));
ok('ia_client.php has NO local FILTER_FLAG_NO_PRIV_RANGE (delegates, does not re-fork)',
    !str_contains($iaSrc, 'FILTER_FLAG_NO_PRIV_RANGE'));

/* =========================================================================
 * (c-F1) STRUCTURAL — CORRECTNESS-REVIEW FINDING F-1: all three resolvers
 * derive their loopback-carve-out/guard-call host from the SHARED
 * ihymnsNormalizeHostLiteral() (never a re-forked bracket-strip regex per
 * file — rule #22), and none of them classify the RAW (possibly still-
 * bracketed) `$host` directly.
 * ========================================================================= */
ok('_cuercodeResolveUrl() derives $hostForCheck via the SHARED ihymnsNormalizeHostLiteral()',
    (bool)preg_match('/\$hostForCheck\s*=\s*ihymnsNormalizeHostLiteral\(\$host\)/', $cuercodeSrc));
ok('_intappsResolveUrl() derives $hostForCheck via the SHARED ihymnsNormalizeHostLiteral()',
    (bool)preg_match('/\$hostForCheck\s*=\s*ihymnsNormalizeHostLiteral\(\$host\)/', $intappsSrc));
ok('_iaResolveUrl() derives $hostForCheck via the SHARED ihymnsNormalizeHostLiteral()',
    (bool)preg_match('/\$hostForCheck\s*=\s*ihymnsNormalizeHostLiteral\(\$host\)/', $iaSrc));
ok('the guard file itself declares ihymnsNormalizeHostLiteral() (not merely referenced elsewhere)',
    (bool)preg_match('/function\s+ihymnsNormalizeHostLiteral\s*\(/', $guardSrc));

/* MUTATION: remove the `!$allowLoopback &&` guard in a mutated copy of
 * cuercode_client.php's resolver -> the structural "gated behind
 * !$allowLoopback" assertion must go red, AND the functional behaviour
 * would widen to "always block private hosts, even with the knob on" (a
 * real behaviour change this mutation proves the guard would catch). */
$mutatedCuercodeUnconditional = str_replace(
    'if (!$allowLoopback && ihymnsHostResolvesPrivate($hostForCheck)) {',
    'if (ihymnsHostResolvesPrivate($hostForCheck)) { // MUTATED: unconditional, loopback-allow no longer skips it',
    (string)file_get_contents($cuercodeFile)
);
ok('MUTATION setup sanity (c1): the !$allowLoopback guard removal actually matched real source',
    $mutatedCuercodeUnconditional !== (string)file_get_contents($cuercodeFile));
$mutatedStripped = osgStripComments($mutatedCuercodeUnconditional);
ok('MUTATION PROOF (c1): removing the !$allowLoopback gate is detected by the structural pattern',
    !(bool)preg_match('/if\s*\(\s*!\$allowLoopback\s*&&\s*ihymnsHostResolvesPrivate\(\$hostForCheck\)\s*\)\s*\{\s*return\s+null;/', $mutatedStripped));
osgWithMutatedSiblingFile($mutatedCuercodeUnconditional, $cuercodeFile, function (string $tmp) use ($phpBin) {
    $result = osgRunIsolated($phpBin, $tmp,
        "var_export(_cuercodeResolveUrl('https://169.254.169.254/', '/api/v1/generate', true) === null);");
    ok('MUTATION PROOF (c1) functional: with the gate removed, the loopback-allow escape hatch no longer works',
        $result['code'] === 0 && trim($result['stdout']) === 'true');
});

/* =========================================================================
 * (d) STRUCTURAL — manage/configuration.php's save_intappsapi / save_cuercode
 * handlers surface a resolve-and-warn heads-up (never blocking), matching
 * save_email's own $smtpHostIsPrivate() precedent.
 * ========================================================================= */
$configSrc = osgStripComments((string)file_get_contents($configFile));

$saveIntappsPos  = strpos($configSrc, "\$action === 'save_intappsapi'");
$saveCuercodePos = strpos($configSrc, "\$action === 'save_cuercode'");
$saveCaptchaPos  = strpos($configSrc, "\$action === 'save_captcha'"); /* the next branch — bounds save_cuercode's span */

ok('save_intappsapi branch found (sanity)', $saveIntappsPos !== false);
ok('save_cuercode branch found (sanity)', $saveCuercodePos !== false);
ok('save_captcha branch found (sanity, bounds save_cuercode below)', $saveCaptchaPos !== false);

$saveIntappsSpan  = ($saveIntappsPos !== false && $saveCuercodePos !== false)
    ? substr($configSrc, $saveIntappsPos, $saveCuercodePos - $saveIntappsPos) : '';
$saveCuercodeSpan = ($saveCuercodePos !== false && $saveCaptchaPos !== false)
    ? substr($configSrc, $saveCuercodePos, $saveCaptchaPos - $saveCuercodePos) : '';

ok('save_intappsapi calls the shared ihymnsHostResolvesPrivate( and sets $saveWarning on a private host',
    str_contains($saveIntappsSpan, 'ihymnsHostResolvesPrivate(') && str_contains($saveIntappsSpan, '$saveWarning'));
ok('save_cuercode calls the shared ihymnsHostResolvesPrivate( and sets $saveWarning on a private host',
    str_contains($saveCuercodeSpan, 'ihymnsHostResolvesPrivate(') && str_contains($saveCuercodeSpan, '$saveWarning'));

/* MUTATION: remove the ihymnsHostResolvesPrivate( call from save_cuercode in
 * a mutated copy -> the span-scoped assertion must go red. */
$mutatedNoWarnCall = str_replace(
    "if (\$cuercodeHostVal !== '' && ihymnsHostResolvesPrivate(\$cuercodeHostVal)) {",
    "if (false) { // MUTATED: ihymnsHostResolvesPrivateREMOVED(\$cuercodeHostVal)",
    (string)file_get_contents($configFile)
);
ok('MUTATION setup sanity (d): the save_cuercode heads-up removal actually matched real source',
    $mutatedNoWarnCall !== (string)file_get_contents($configFile));
$mutStripped = osgStripComments($mutatedNoWarnCall);
$mutCuercodePos = strpos($mutStripped, "\$action === 'save_cuercode'");
$mutCaptchaPos  = strpos($mutStripped, "\$action === 'save_captcha'");
$mutSpan = ($mutCuercodePos !== false && $mutCaptchaPos !== false)
    ? substr($mutStripped, $mutCuercodePos, $mutCaptchaPos - $mutCuercodePos) : '__NOT_FOUND__';
ok('MUTATION PROOF (d): removing the save_cuercode heads-up call is detected',
    !str_contains($mutSpan, 'ihymnsHostResolvesPrivate('));

/* =========================================================================
 * (e) TREE SCAN — no second copy of the private-address check anywhere (#2111)
 *
 * ELI5: read every PHP file in the app and look for the tell-tale signs of
 * somebody writing their own "is this address private?" check, instead of
 * using network_guard.php. Any file showing those signs fails this test,
 * unless it is on the short list below with a written reason.
 *
 * WHY FROM THE TREE: until #2111 this file only checked a TYPED list of three
 * clients (CueRCode, IntApps, Internet Archive). The webhook sender was not on
 * the list, so its own copy of the check went unnoticed for months (rule #34:
 * a guard built from a list you typed cannot see what you forgot to type).
 * This scan finds files by walking the folders, so a new client is covered the
 * day it is written.
 *
 * THE TELL-TALE SIGNS (searched in code only — comments are removed first, so
 * describing the check in a comment is fine):
 *   filter-flags     PHP's built-in private/reserved range flags
 *   metadata-octets  the numbers 169 and 254 close together on one line (the
 *                    cloud-metadata address, which every hand-written range
 *                    table must contain)
 *   rfc1918-octets   the numbers 192 and 168 close together on one line
 *   dns-lookup       looking a host name up (gethostbyname, gethostbynamel,
 *                    dns_get_record) — checking where a name goes is the
 *                    guard's job
 *   byte-parse       inet_pton(), the usual start of a hand-written byte check
 *
 * WHAT IT CANNOT SEE: a check written with none of these signs (for example
 * only a "starts with 10." test), and anything outside appWeb/. Files under any
 * vendor/ folder (third-party libraries) are skipped.
 *
 * THE SHORT LIST is COUNT-EXACT: each entry says how many signs that file is
 * allowed. One more sign anywhere fails; one fewer also fails, so an entry that
 * is no longer needed gets noticed and removed instead of hiding a future copy.
 * ========================================================================= */
const OSG_FORK_SIGNS = [
    'filter-flags'    => '/FILTER_FLAG_(?:NO_PRIV|NO_RES|GLOBAL)_RANGE/',
    'metadata-octets' => '/\b169\b[^\n]{0,40}?\b254\b/',
    'rfc1918-octets'  => '/\b192\b[^\n]{0,40}?\b168\b/',
    'dns-lookup'      => '/\b(?:gethostbynamel|gethostbyname|dns_get_record)\s*\(/',
    'byte-parse'      => '/\binet_pton\s*\(/',
];

/* Paths are relative to appWeb/. The ONE home of the check is not on this list:
   it is skipped outright, because it is the one place the check belongs. */
const OSG_GUARD_HOME = 'public_html/includes/network_guard.php';
const OSG_ALLOWED_SIGNS = [
    /* Not a check on where THIS server connects: it decides whether a visitor's
       own address is worth looking up for a country. The lookup it then makes
       goes to a fixed provider. */
    'public_html/includes/ip_geolocation.php' => 1,
    /* Not a check on where this server connects: it decides whether the hop in
       front of us is a trusted local proxy when reading a visitor's address. */
    'public_html/includes/activity_log.php'   => 1,
    /* Not a check on where this server connects: it matches a visitor's
       connection against Cloudflare's published ranges. */
    'public_html/includes/cloudflare_ranges.php' => 1,
];

/** Remove comments from PHP source but keep the line count, so a reported line
 *  number still matches the file. Uses PHP's own tokenizer, so a comment marker
 *  inside a string is not mistaken for a comment. */
function osgCodeOnly(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok) && ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)) {
            $out .= str_repeat("\n", substr_count($tok[1], "\n"));
        } else {
            $out .= is_array($tok) ? $tok[1] : $tok;
        }
    }
    return $out;
}

/** Every tell-tale sign in one file's code, as "line N: sign" strings. */
function osgForkSigns(string $src): array
{
    $found = [];
    foreach (explode("\n", osgCodeOnly($src)) as $i => $line) {
        foreach (OSG_FORK_SIGNS as $name => $re) {
            if (preg_match($re, $line) === 1) {
                $found[] = 'line ' . ($i + 1) . ': ' . $name;
            }
        }
    }
    return $found;
}

/** Read every PHP file under appWeb/ (skipping vendor/ folders and this test's
 *  own throwaway mutant files) into [relative path => source]. */
function osgReadTree(string $appWebDir): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($appWebDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $f->getPathname());
        if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/')
            || str_starts_with($f->getFilename(), 'zz_ihymns_osg_mutant_')) {
            continue;
        }
        $files[substr($path, strlen($appWebDir) + 1)] = (string)file_get_contents($f->getPathname());
    }
    ksort($files);
    return $files;
}

/** The scan itself: a list of problems, empty when the tree is clean. Takes the
 *  files as data so the proofs below can run it on a changed copy in memory. */
function osgScanForForks(array $files, array $allowed): array
{
    $problems = [];
    foreach ($files as $rel => $src) {
        if ($rel === OSG_GUARD_HOME) {
            continue;
        }
        $signs = osgForkSigns($src);
        $want  = $allowed[$rel] ?? 0;
        if (count($signs) !== $want) {
            $problems[] = "{$rel}: expected {$want} sign(s), found " . count($signs)
                . ($signs ? ' (' . implode(', ', array_slice($signs, 0, 5)) . ')' : '');
        }
    }
    foreach (array_keys($allowed) as $rel) {
        if (!array_key_exists($rel, $files)) {
            $problems[] = "{$rel}: on the allowed list but no longer exists";
        }
    }
    return $problems;
}

$osgAppWeb = $repo . '/appWeb';
$osgTree   = osgReadTree($osgAppWeb);

/* The walk must really have walked: it found plenty of files, including the
   guard, and every file that opens a network connection, worked out from the
   code rather than typed. The four known outbound clients are a FLOOR — the walk
   must find at least these — not the list being checked. */
$osgOutbound = array_keys(array_filter($osgTree,
    static fn(string $src): bool => (bool)preg_match('/\b(?:curl_init|fsockopen|stream_socket_client)\s*\(/', osgCodeOnly($src))));
ok('(e0) the tree walk read a realistic number of PHP files (more than 300)', count($osgTree) > 300);
ok('(e0) the tree walk found the guard itself', array_key_exists(OSG_GUARD_HOME, $osgTree));
foreach (['public_html/includes/cuercode_client.php', 'public_html/includes/intapps_client.php',
          'public_html/includes/ia_client.php', 'public_html/includes/webhooks.php'] as $osgFloor) {
    ok("(e0) the outbound-client search, worked out from the code, finds {$osgFloor}", in_array($osgFloor, $osgOutbound, true));
}

$osgProblems = osgScanForForks($osgTree, OSG_ALLOWED_SIGNS);
ok('(e1) no file outside network_guard.php carries its own private-address check (count-exact short list)'
    . ($osgProblems ? ' — ' . implode('; ', array_slice($osgProblems, 0, 5)) : ''),
    $osgProblems === []);

/* PROOFS that the scan can fail (rule #34). Each runs the same scan on a copy of
   the tree changed in memory — the real files are never touched. */

/* (e-p1) Each sign on its own is detected in code, and ignored in a comment. */
$osgSignSamples = [
    'filter-flags'    => 'filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE);',
    'metadata-octets' => 'if ($b0 === 169 && $b1 === 254) { return false; }',
    'rfc1918-octets'  => "if (str_starts_with(\$ip, '192.168.')) { return true; }",
    'dns-lookup'      => '$ips = gethostbynamel($host);',
    'byte-parse'      => '$packed = inet_pton($ip);',
];
foreach ($osgSignSamples as $osgName => $osgLine) {
    $osgInCode    = osgForkSigns("<?php\n" . $osgLine . "\n");
    $osgInComment = osgForkSigns("<?php\n/* " . $osgLine . " */\n// " . $osgLine . "\n");
    ok("PROOF (e-p1): the '{$osgName}' sign is found in code", $osgInCode === ["line 2: {$osgName}"]);
    ok("PROOF (e-p1): the '{$osgName}' sign is ignored inside a comment", $osgInComment === []);
}

/* (e-p2) Put a piece of the deleted webhook copy back into webhooks.php: the
   scan must go red and name that file. */
$osgWithOldFork = $osgTree;
$osgWithOldFork['public_html/includes/webhooks.php'] .= "\nfunction _webhookIpv4IsPublic(int \$b0, int \$b1): bool\n{\n"
    . "    if (\$b0 === 169 && \$b1 === 254) { return false; }\n    return true;\n}\n";
$osgP2 = osgScanForForks($osgWithOldFork, OSG_ALLOWED_SIGNS);
ok('PROOF (e-p2): re-adding a piece of the old webhook range check to webhooks.php turns the scan red, naming webhooks.php',
    count($osgP2) === 1 && str_starts_with($osgP2[0], 'public_html/includes/webhooks.php:'));

/* (e-p3) A brand-new outbound client, on nobody's list, with its own check:
   found purely because the walk reads every file. */
$osgWithNewClient = $osgTree;
$osgWithNewClient['public_html/includes/zz_imaginary_new_client.php'] = "<?php\n\$ch = curl_init();\n"
    . "if (!filter_var(\$ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)) { return null; }\n";
$osgP3 = osgScanForForks($osgWithNewClient, OSG_ALLOWED_SIGNS);
ok('PROOF (e-p3): a new outbound client with its own range check, named on no list, turns the scan red',
    count($osgP3) === 1 && str_starts_with($osgP3[0], 'public_html/includes/zz_imaginary_new_client.php:'));

/* (e-p4) An allowed file gaining ONE more sign is still caught (count-exact). */
$osgWithExtra = $osgTree;
$osgWithExtra['public_html/includes/ip_geolocation.php'] .= "\n\$x = dns_get_record(\$h, DNS_A);\n";
$osgP4 = osgScanForForks($osgWithExtra, OSG_ALLOWED_SIGNS);
ok('PROOF (e-p4): one extra sign in a file on the short list turns the scan red',
    count($osgP4) === 1 && str_starts_with($osgP4[0], 'public_html/includes/ip_geolocation.php:'));

/* (e-p5) An entry for a file that no longer has the signs is reported as stale, so the short list cannot
   quietly keep room for a future copy. */
$osgP5 = osgScanForForks($osgTree, OSG_ALLOWED_SIGNS + ['public_html/manage/configuration.php' => 3]);
ok('PROOF (e-p5): a stale short-list entry is reported',
    count($osgP5) === 1 && str_contains($osgP5[0], 'configuration.php: expected 3 sign(s), found 0'));

/* =========================================================================
 * (f) STRUCTURAL — the webhook sender uses the shared check and connects to an
 * address that check returned (#2111).
 *
 * ELI5: webhooks must ask network_guard.php, and must then connect to one of the
 * very addresses it approved — not look the name up a second time, which is how
 * a name that changes its answer (DNS rebinding) would slip through.
 * ========================================================================= */
$webhooksFile  = $repo . '/appWeb/public_html/includes/webhooks.php';
$webhookAdmin  = $repo . '/appWeb/public_html/includes/webhook_admin.php';
$webhooksRaw   = (string)file_get_contents($webhooksFile);

/** Code of one function (comments removed), or '' when it is not found. */
function osgFunctionBody(string $src, string $fn): string
{
    $code = osgCodeOnly($src);
    if (preg_match('/function\s+' . preg_quote($fn, '/') . '\s*\(.*?\n\}\n/s', $code, $m) !== 1) {
        return '';
    }
    return $m[0];
}

/** The four structural facts about webhooks, as [label => bool]. */
function osgWebhookFacts(string $webhooksSrc, string $adminSrc): array
{
    $wrap = osgFunctionBody($webhooksSrc, 'webhookCheckTargetHost');
    $post = osgFunctionBody($webhooksSrc, 'webhookHttpPost');
    return [
        'webhooks.php loads includes/network_guard.php'
            => str_contains(osgCodeOnly($webhooksSrc), "'network_guard.php'"),
        'webhookCheckTargetHost() asks the shared ihymnsHostCheck() and hands back an address it returned'
            => str_contains($wrap, 'ihymnsHostCheck($host)') && str_contains($wrap, "\$check['ips'][0]"),
        'webhookHttpPost() checks through webhookCheckTargetHost() and connects (CURLOPT_RESOLVE) to the address it returned'
            /* The second argument is the only switch that lets a private address through, so it is pinned
               exactly: written as `true` (or anything wider) it would turn the refusal off. */
            => str_contains($post, '$target = webhookCheckTargetHost($host, $allowLoopback && $isLoopbackHost);')
               && (bool)preg_match("/\\\$pinIp\s*=\s*\(string\)\\\$target\['ip'\];/", $post)
               && (bool)preg_match('/CURLOPT_RESOLVE\s*=>\s*\[\$host\s*\.\s*\'\:\'\s*\.\s*\$port\s*\.\s*\'\:\'\s*\.\s*\$pinIp\]/', $post),
        'webhook_admin.php checks a saved URL through the same webhookCheckTargetHost()'
            => str_contains(osgCodeOnly($adminSrc), 'webhookCheckTargetHost($host, false);'),
    ];
}

$osgAdminRaw = (string)file_get_contents($webhookAdmin);
foreach (osgWebhookFacts($webhooksRaw, $osgAdminRaw) as $osgLabel => $osgFact) {
    ok("(f) {$osgLabel}", $osgFact);
}

/* PROOF (f-p1): make the sender look the name up AGAIN for the connection (the
   rebinding mistake). The "connects to the address it returned" fact must go
   red — and the tree scan must ALSO go red, because a lookup outside the guard
   is one of its signs. */
$osgRelookup = str_replace("\$pinIp = (string)\$target['ip'];", "\$pinIp = (string)gethostbyname(\$host);", $webhooksRaw);
ok('PROOF (f-p1) setup sanity: the pin line was found in real source', $osgRelookup !== $webhooksRaw);
$osgFactsP1 = osgWebhookFacts($osgRelookup, $osgAdminRaw);
ok('PROOF (f-p1): connecting to a second lookup instead of the checked address is detected',
    $osgFactsP1['webhookHttpPost() checks through webhookCheckTargetHost() and connects (CURLOPT_RESOLVE) to the address it returned'] === false);
$osgTreeP1 = $osgTree;
$osgTreeP1['public_html/includes/webhooks.php'] = $osgRelookup;
ok('PROOF (f-p1): the same change also turns the tree scan red', osgScanForForks($osgTreeP1, OSG_ALLOWED_SIGNS) !== []);

/* PROOF (f-p2): make the wrapper stop asking the shared check. */
$osgNoShared = str_replace('$check = ihymnsHostCheck($host);', "\$check = ['private' => false, 'ips' => [\$host]];", $webhooksRaw);
ok('PROOF (f-p2) setup sanity: the shared-check call was found in real source', $osgNoShared !== $webhooksRaw);
ok('PROOF (f-p2): a wrapper that no longer asks ihymnsHostCheck() is detected',
    osgWebhookFacts($osgNoShared, $osgAdminRaw)['webhookCheckTargetHost() asks the shared ihymnsHostCheck() and hands back an address it returned'] === false);

/* PROOF (f-p3): make the save-time check go its own way. */
$osgAdminForked = str_replace('webhookCheckTargetHost($host, false)', 'array_fill(0, 1, $host)', $osgAdminRaw);
ok('PROOF (f-p3) setup sanity: the save-time call was found in real source', $osgAdminForked !== $osgAdminRaw);
ok('PROOF (f-p3): a save-time check that no longer uses webhookCheckTargetHost() is detected',
    osgWebhookFacts($webhooksRaw, $osgAdminForked)['webhook_admin.php checks a saved URL through the same webhookCheckTargetHost()'] === false);

/* (g) FUNCTIONAL — the host check and the yes/no answer always agree, and the
   address handed back is one that was judged. Literal hosts only (no DNS). */
foreach (['8.8.8.8', '10.0.0.1', '[::1]', '64:ff9b::a9fe:a9fe', '%31%32%37.0.0.1', '', '2001:4860:4860::8888'] as $osgH) {
    $osgC = ihymnsHostCheck($osgH);
    ok("(g) ihymnsHostCheck('{$osgH}') and ihymnsHostResolvesPrivate() give the same verdict",
        $osgC['private'] === ihymnsHostResolvesPrivate($osgH));
}
ok("(g) ihymnsHostCheck('[2001:4860:4860::8888]') hands back the bare address it judged",
    ihymnsHostCheck('[2001:4860:4860::8888]') === ['private' => false, 'ips' => ['2001:4860:4860::8888']]);
ok("(g) ihymnsHostCheck('0x7f000001') hands back the decoded address it judged, and refuses it",
    ihymnsHostCheck('0x7f000001') === ['private' => true, 'ips' => ['127.0.0.1']]);

/* =========================================================================
 * REPORT
 * ========================================================================= */
echo "\n{$passed} passed, {$failed} failed";
if ($failed > 0) {
    echo "\n";
    exit(1);
}
echo "\n\nNo PHP file under appWeb/ carries its own private-address check (tree scan, short list count-exact), "
   . "the webhook sender checks through the shared core and connects to an address it approved, and "
   . "all three outbound-service clients (CueRCode, IntApps, Internet Archive) refuse a private/reserved destination "
   . "(including the 169.254.169.254 cloud-metadata address) through the ONE shared "
   . "ihymnsHostResolvesPrivate() core, skip that check ONLY via the same knob that "
   . "already unlocks the local-test loopback carve-out, leave every pre-existing "
   . "case byte-identical, and the Configuration save handlers surface a heads-up "
   . "(never a block) when an admin saves a base URL that resolves to one.\n";
exit(0);
