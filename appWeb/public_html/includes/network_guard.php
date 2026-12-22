<?php

declare(strict_types=1);

/**
 * iHymns — shared outbound-host SSRF guard (security audit finding L-2, 2026-08-30)
 *
 * ELI5
 * ----
 * Before this server calls out to an admin-configured web address (CueRCode,
 * IntApps, …), this file answers one question: "does that address actually
 * point somewhere on the OPEN internet, or does it secretly point back at
 * THIS server or its private network (127.0.0.1, a cloud-metadata endpoint
 * like 169.254.169.254, a private 10.x/192.168.x address)?" If it points
 * inward, the caller should refuse to dial it — an admin-configured URL
 * that reaches an internal service instead of the real outside service is
 * exactly the SSRF (Server-Side Request Forgery) shape this file exists to
 * catch.
 *
 * DETAILED — WHY A SHARED MODULE (CLAUDE.md modularity rule)
 * ------------------------------------------------------------------------
 * `manage/configuration.php` already carries this exact check as a
 * page-local closure (`$smtpHostIsPrivate`, #1304) for the SMTP "Send test
 * email" host. The L-2 security-audit finding needed the IDENTICAL check
 * for `includes/cuercode_client.php`'s and `includes/intapps_client.php`'s
 * own outbound base URLs — resolve a host to its IP(s), then test each
 * against PHP's private/reserved-range filter. Rather than a THIRD (and
 * FOURTH) hand-copied version of the same ~15 lines free to drift
 * independently, this file is the ONE place that logic lives; both client
 * files below call it. `manage/configuration.php`'s SMTP
 * "send test email" warning had its own copy until #2111 and calls this file
 * too.
 *
 * WEBHOOKS (#2111): includes/webhooks.php used to carry its own private copy of
 * the address check. It now calls this file too: ihymnsHostCheck() looks the host
 * up and judges it, and hands back the addresses it judged so the webhook sender
 * can connect to one of exactly those. So every outbound client that checks where
 * it is about to connect now uses this one file.
 *
 * PURE / SIDE-EFFECT-FREE TO REQUIRE: this file only declares functions.
 * It makes no DNS lookups, no HTTP calls, and touches no global state at
 * require time — the same discipline `cuercode_client.php`'s own doc-block
 * promises for itself.
 *
 * @see appWeb/public_html/manage/configuration.php       $smtpHostIsPrivate() — the pattern this mirrors (#1304)
 * @see appWeb/public_html/includes/cuercode_client.php   _cuercodeResolveUrl() — a caller
 * @see appWeb/public_html/includes/intapps_client.php    _intappsResolveUrl() — a caller
 * @see appWeb/public_html/includes/ia_client.php          _iaResolveUrl() — a caller
 * @see appWeb/public_html/includes/webhooks.php           webhookCheckTargetHost() — a caller (#2111)
 * @see tests/php/test-outbound-ssrf-guard.php            the standing guard for this file + its callers
 * @link https://www.php.net/manual/en/filter.filters.flags.php  FILTER_FLAG_NO_PRIV_RANGE / FILTER_FLAG_NO_RES_RANGE
 * @link https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
 *
 * CORRECTNESS-REVIEW FIX F-1 (2026-08-30, .claude sessions correctness pass)
 * ----------------------------------------------------------------------------
 * ELI5: this guard had a blind spot. Type a web address with square brackets
 * around an IPv6 number — `https://[::1]/` — or type an IP as one long
 * plain number instead of the usual dotted/colon form — `https://2130706433/`
 * (which is just 127.0.0.1 written as one 32-bit number) — and the guard used
 * to shrug and say "not private", even though that address really is this
 * server's own loopback. The fix teaches it to recognise BOTH spellings
 * before it decides.
 *
 * DETAILED — WHY THIS WAS MISSED THE FIRST TIME
 * PHP's own `parse_url()` hands back an IPv6 host WITH its square brackets
 * still attached (`[::1]`, `[fd00::1]`) — that's correct URL syntax, it's how
 * you write an IPv6 literal in a URL so the colons inside it aren't confused
 * with the `:port` separator. But `filter_var($host, FILTER_VALIDATE_IP)`
 * validates a BARE address and rejects the brackets outright, so `[::1]` fell
 * through to the "treat it as a hostname, try DNS" branch — where a real DNS
 * lookup for the literal string `[::1]` obviously finds nothing, and this
 * function's own documented "unresolvable = not private" fallback (see
 * `ihymnsHostResolvesPrivate()`'s doc-block below) let it through as "safe".
 * `curl`, meanwhile, understands the bracket syntax perfectly and dials the
 * real `::1` — so the guard and the thing it is guarding disagreed about
 * where the request was actually going. Same story for a NUMERIC IPv4 host
 * (`0x7f000001` hex, or `2130706433` decimal): some resolvers/clients accept
 * that single-number form as shorthand for `127.0.0.1`, but `filter_var()`
 * only accepts the familiar dotted-quad shape, so that spelling slipped
 * through the same way. `ihymnsNormalizeHostLiteral()` strips the brackets
 * (leaving a genuine hostname untouched — a hostname is never bracketed) and
 * `_ihymnsNumericIpv4ToDotted()` decodes the numeric forms into an ordinary
 * dotted-quad BEFORE either the loopback carve-out in each caller or the
 * private-range check below ever look at the host, so both now see and judge
 * the SAME address curl will actually dial.
 *
 * @see tests/php/test-outbound-ssrf-guard.php   truth-table rows (a10)-(a20), mutation-proven
 */

/**
 * ELI5: if this host is an IPv6 literal written the way a URL requires it
 * (wrapped in square brackets, e.g. `[::1]`), hand back the bare address
 * underneath (`::1`) so it can be compared/classified like any other IP.
 * WHY (F-1, 2026-08-30): `parse_url()` always returns an IPv6 host WITH its
 * brackets — that's correct URL syntax — but every comparison downstream
 * (the `in_array($host, ['127.0.0.1', '::1', 'localhost'])` loopback
 * carve-out in each client, and `filter_var(..., FILTER_VALIDATE_IP)` in
 * `ihymnsHostResolvesPrivate()` below) expects the BARE form and silently
 * fails to match the bracketed one — which is exactly how `[::1]` and
 * `[fd00:ec2::254]` slipped past the SSRF guard. A plain hostname is never
 * bracketed, so this is a no-op for every non-IPv6-literal input; it never
 * needs to inspect what's inside the brackets, only strip them.
 *
 * @param string $host As returned by `parse_url()['host']`. Case doesn't
 *                      matter to this function — it only looks at the first
 *                      and last characters.
 * @return string The bare host with a surrounding `[...]` pair removed, or
 *                the input unchanged if it wasn't wrapped in one.
 */
function ihymnsNormalizeHostLiteral(string $host): string
{
    $len = strlen($host);
    if ($len >= 2 && $host[0] === '[' && $host[$len - 1] === ']') {
        return substr($host, 1, -1);
    }
    return $host;
}

/**
 * ELI5: if this host is really just an IP address spelled out as ONE long
 * number instead of the usual dotted form (`2130706433` decimal, or
 * `0x7f000001` hex — both mean `127.0.0.1`), turn it back into the familiar
 * dotted-quad string. Anything else — a real hostname, a malformed number, a
 * number outside the 32-bit range an IPv4 address can hold — hands back
 * `null` untouched.
 * WHY (F-1 SD-1, 2026-08-30): this "one giant number" spelling of an IPv4
 * address is old BSD `inet_aton()` shorthand that some HTTP clients' host
 * resolution still honours, but `filter_var(..., FILTER_VALIDATE_IP)` only
 * ever accepts the dotted-quad form — so `ihymnsHostResolvesPrivate('127.0.0.1'
 * spelled as 0x7f000001)` used to fall through to "try DNS", find nothing,
 * and report "not private" for what curl would actually dial as loopback.
 * Deliberately narrow: only the two UNAMBIGUOUS single-number forms (plain
 * decimal digits, or a `0x` hex prefix) are decoded — a partial/dotted
 * mixed-radix form (`0177.0.0.1`) is NOT handled here, so an ambiguous
 * leading-zero decimal string (which traditionally means octal in this same
 * BSD parsing family) is deliberately rejected rather than guessed at: the
 * `(string)$val !== $host` round-trip check below fails closed on exactly
 * that case (e.g. `'0177'` decodes to `177`, whose string form doesn't match
 * the original `'0177'`, so this returns `null` and the host falls through
 * to the ordinary hostname/DNS path instead of a silently-wrong guess).
 *
 * @param string $host A host string that is NOT already a valid literal IP
 *                      (callers check `filter_var(...FILTER_VALIDATE_IP)`
 *                      first — this function only handles what that one
 *                      already rejected).
 * @return string|null A dotted-quad IPv4 string, or null if `$host` isn't
 *                      one of the two recognised numeric forms.
 */
function _ihymnsNumericIpv4ToDotted(string $host): ?string
{
    if (preg_match('/^0x[0-9a-f]+$/i', $host) === 1) {
        /* PHP 8.6: hexdec() gives a notice when the number is too big to convert
           exactly. An IPv4 address needs at most 8 hex digits (ignoring leading
           zeros), so anything longer is "not a numeric IPv4" — the same null the
           range check below would have returned, minus the notice. */
        if (strlen(ltrim(substr($host, 2), '0')) > 8) {
            return null;
        }
        $val = hexdec(substr($host, 2));
    } elseif (preg_match('/^[0-9]+$/', $host) === 1) {
        $val = (int)$host;
        if ((string)$val !== $host) {
            return null;                              /* ambiguous leading-zero / overflow form — reject, don't guess */
        }
    } else {
        return null;
    }
    if ($val < 0 || $val > 4294967295) {
        return null;                                  /* outside the 32-bit range an IPv4 address can hold */
    }
    return long2ip($val);
}

/**
 * ELI5: if this IPv6 address is really an IPv4 address wearing an IPv6
 * costume (`::ffff:127.0.0.1`), hand back the plain IPv4 underneath
 * (`127.0.0.1`); otherwise null.
 *
 * WHY this exists: an "IPv4-mapped IPv6 address" (the `::ffff:0:0/96` block)
 * is how an IPv6 socket talks to an IPv4 host — `::ffff:127.0.0.1` routes to
 * exactly the same loopback `127.0.0.1` would. But `filter_var()`'s
 * FILTER_FLAG_NO_RES_RANGE / _NO_PRIV_RANGE flags classify that mapped block
 * INCONSISTENTLY across PHP/libc builds: on one runner `::ffff:127.0.0.1`
 * comes back "reserved" (correct), on another it comes back a perfectly
 * public IPv6 address — the exact CI-passes-here / CI-fails-there split that
 * flagged this. Extracting the embedded IPv4 and classifying THAT (IPv4
 * range classification IS reliable and consistent everywhere) makes the
 * verdict deterministic and, more importantly, matches what curl would
 * actually dial. So `::ffff:10.0.0.1`, `::ffff:169.254.169.254`, etc. are
 * now caught for certain, not by luck of the build.
 * @link https://en.wikipedia.org/wiki/IPv6#IPv4-mapped_IPv6_addresses
 *
 * @param string $ip A candidate IP string.
 * @return string|null The embedded dotted-quad IPv4, or null if $ip is not a
 *                      valid IPv4-mapped IPv6 address.
 */
function _ihymnsIpv4MappedToDotted(string $ip): ?string
{
    $packed = @inet_pton($ip);                        /* parses ::ffff:127.0.0.1 AND ::ffff:7f00:1 to 16 bytes */
    if ($packed === false || strlen($packed) !== 16) {
        return null;                                  /* not a valid IPv6 address */
    }
    /* IPv4-mapped IPv6 = 10 zero bytes, then 0xffff, then the 4 IPv4 bytes. */
    if (substr($packed, 0, 12) !== "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
        return null;
    }
    $dotted = @inet_ntop(substr($packed, 12));        /* the trailing 4 bytes -> dotted-quad IPv4 */
    return $dotted === false ? null : $dotted;
}

/**
 * The address ranges PHP's own filter does not refuse, but we must (#2111).
 *
 * ELI5: PHP has a built-in way of asking "is this a private address?", and we use
 * it. But it misses some addresses we must never connect to. This function covers
 * exactly those, and nothing else — everything else is left to the built-in check.
 *
 * IPv4 (the familiar four-number addresses):
 *
 *   100.64.0.0/10 — "carrier-grade NAT" (RFC 6598). Internet providers and several
 *     hosting companies use these for their own internal networks. PHP's filter
 *     treats them as ordinary public addresses — the same class of mistake as
 *     letting a request reach 169.254.169.254, which is how servers get talked into
 *     handing over their own cloud credentials.
 *   224.0.0.0/4 — multicast. Never somewhere a normal web request should go.
 *
 * IPv6 (the newer, longer addresses):
 *
 *   ff00::/8 — IPv6 multicast.
 *   64:ff9b::/96 — the NAT64 prefix. On a network that translates IPv6 to IPv4, the
 *     last 32 bits ARE an IPv4 address, so 64:ff9b::a9fe:a9fe reaches
 *     169.254.169.254. Refused only when that hidden IPv4 address is itself
 *     private, so a genuinely public one still works.
 *   2002::/16 — "6to4". The hidden IPv4 address sits in the next 32 bits. Same rule.
 *   ::/96 — the old "IPv4-compatible" form. The hidden IPv4 address is the last 32
 *     bits. Same rule.
 *
 * HOW THIS WAS FOUND — worth keeping, because the same mistake happened twice.
 *
 * includes/webhooks.php had grown its OWN copy of this check, which rule #49
 * forbids. (That copy has since been deleted, and webhooks now use this file —
 * see ihymnsHostCheck() below.) Before replacing that copy, both were run against the same addresses,
 * and the supposedly-authoritative shared version turned out to be the WEAKER of
 * the two: it called 100.64.0.1 and 224.0.0.1 public. That was fixed on 2026-09-08,
 * and this comment then said "IPv6's private and reserved ranges ARE understood by
 * PHP's filter, so there is nothing to add for them".
 *
 * (Corrected 2026-09-14.) That was wrong. The comparison had only used IPv4
 * addresses. An independent review ran IPv6 ones and found the gaps above still
 * open — including the NAT64 route to the cloud-credentials address. The lesson is
 * the same one twice over: before consolidating onto a shared component, compare
 * the two across EVERY kind of input, not only the kind you thought of first.
 *
 * WHAT THIS CANNOT DO: it judges addresses, not names. A hostname that resolves into
 * one of these ranges is caught only because the caller resolves it first.
 *
 * @param string $ip A textual IPv4 or IPv6 address. Anything else returns false,
 *                   leaving the verdict to the checks around it.
 * @return bool true when the address is in one of the ranges above.
 */
function _ihymnsAddressFilterVarMisses(string $ip): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    $b = array_values(unpack('C*', $packed));

    if (count($b) === 4) {
        /* 100.64.0.0/10 — carrier-grade NAT (RFC 6598) */
        if ($b[0] === 100 && $b[1] >= 64 && $b[1] <= 127) {
            return true;
        }
        /* Documentation ranges (RFC 5737) and benchmarking (RFC 2544): never real
           destinations, so a name pointing at one is refused (#2229). */
        if (($b[0] === 192 && $b[1] === 0 && $b[2] === 2)
            || ($b[0] === 198 && $b[1] === 51 && $b[2] === 100)
            || ($b[0] === 203 && $b[1] === 0 && $b[2] === 113)
            || ($b[0] === 198 && ($b[1] === 18 || $b[1] === 19))) {
            return true;
        }
        /* 192.88.99.0/24 — the old 6to4 relay anycast block (RFC 7526, retired): never a real destination (#2111) */
        if ($b[0] === 192 && $b[1] === 88 && $b[2] === 99) {
            return true;
        }
        /* 224.0.0.0/4 — multicast */
        return $b[0] >= 224 && $b[0] <= 239;
    }
    if (count($b) !== 16) {
        return false;
    }
    /* ff00::/8 — IPv6 multicast */
    if ($b[0] === 0xff) {
        return true;
    }
    /* fec0::/10 — the old IPv6 "site-local" block (RFC 3879, deprecated). It was the
       IPv6 twin of 10.x / 192.168.x, so it must be refused like them (#2111). */
    if ($b[0] === 0xfe && ($b[1] & 0xc0) === 0xc0) {
        return true;
    }
    /* More ranges that are never a real public destination (#2229):
         2001::/32     Teredo (a tunnel; the real address is hidden, so refuse all)
         2001:db8::/32 documentation (RFC 3849)
         2001:2::/48   benchmarking (RFC 5180)
         64:ff9b:1::/48 local-use NAT64 prefix (RFC 8215) */
    if ($b[0] === 0x20 && $b[1] === 0x01
        && (($b[2] === 0x00 && $b[3] === 0x00)
            || ($b[2] === 0x0d && $b[3] === 0xb8)
            || ($b[2] === 0x00 && $b[3] === 0x02 && $b[4] === 0x00 && $b[5] === 0x00))) {
        return true;
    }
    if ($b[0] === 0x00 && $b[1] === 0x64 && $b[2] === 0xff && $b[3] === 0x9b
        && $b[4] === 0x00 && $b[5] === 0x01) {
        return true;
    }
    /* Transition forms that hide an IPv4 address inside an IPv6 one. Pull the IPv4
       address out and judge it by exactly the same rules as a plain IPv4 address.

       This made the shared check AT LEAST as strict as the webhook copy it replaced
       (webhookIpIsPublic(), deleted from includes/webhooks.php in #2111) — not
       identical to it. (Corrected 2026-09-14: this said "mirroring" it.) Two reviews
       ran both over many addresses (180,000 on 2026-09-14, 426,000 when the copy was
       deleted) and found the shared check slightly STRICTER in one place: IPv6
       addresses written with a dotted IPv4 tail, such as ::8.8.8.8, which PHP's own
       filter refuses before this function is reached. That is the safe direction. It is written down so nobody "fixes" the
       difference by weakening this check. */
    $embedded = null;
    if ($b[0] === 0x00 && $b[1] === 0x64 && $b[2] === 0xff && $b[3] === 0x9b
        && array_sum(array_slice($b, 4, 8)) === 0) {
        $embedded = array_slice($b, 12, 4);                 /* 64:ff9b::/96 — NAT64 */
    } elseif ($b[0] === 0x20 && $b[1] === 0x02) {
        $embedded = array_slice($b, 2, 4);                  /* 2002::/16 — 6to4 */
    } elseif (array_sum(array_slice($b, 0, 8)) === 0 && $b[8] === 0xff && $b[9] === 0xff
        && $b[10] === 0x00 && $b[11] === 0x00) {
        $embedded = array_slice($b, 12, 4);                 /* ::ffff:0:0:0/96 — IPv4-translated (RFC 2765) */
    } elseif (array_sum(array_slice($b, 0, 12)) === 0) {
        $embedded = array_slice($b, 12, 4);                 /* ::/96 — IPv4-compatible */
    }
    if ($embedded === null) {
        return false;
    }
    $v4 = implode('.', $embedded);
    return !filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        || _ihymnsAddressFilterVarMisses($v4);
}

/**
 * Is this one address somewhere we must never connect to? (#2111)
 *
 * ELI5: give it a single IP address. It answers "yes, keep away" for anything
 * private, internal, reserved or hidden inside another address, and "no" only
 * for an ordinary address on the open internet.
 *
 * WHY THIS IS ITS OWN FUNCTION: it is the part of the check that judges an
 * ADDRESS, split out from the part that looks a NAME up. The webhook sender needs
 * the two apart, because it connects to the exact address that was checked
 * (see ihymnsHostCheck() below for why that matters). Before #2111 the webhook
 * sender carried its own private copy of this judgement instead.
 *
 * Anything that is not a readable IP address counts as "keep away". That is the
 * safe answer: we cannot vouch for something we cannot read.
 *
 * @param string $ip A textual IPv4 or IPv6 address, as a name lookup returns it.
 * @return bool true when the address must not be connected to.
 */
function ihymnsAddressIsPrivate(string $ip): bool
{
    /* Judge the address AND, if it is an IPv4-mapped IPv6 address, the plain
       IPv4 underneath — filter_var()'s IPv6 reserved/private flags handle the
       ::ffff:0:0/96 block inconsistently across builds, so we check the
       embedded IPv4 directly for a deterministic verdict (see
       _ihymnsIpv4MappedToDotted). */
    $candidates = [$ip];
    $mapped = _ihymnsIpv4MappedToDotted($ip);
    if ($mapped !== null) {
        /* An IPv4-mapped address is judged ONLY as the IPv4 address inside it.
           PHP 8.6's own filter refuses the whole ::ffff:0:0/96 block, which would
           make ::ffff:8.8.8.8 (really the public 8.8.8.8) look private there but
           not on 8.4/8.5 — so the verdict must not depend on how the filter treats
           the IPv6 spelling. Private ones (::ffff:10.0.0.1) are still caught,
           because the embedded IPv4 is checked. */
        $candidates = [$mapped];
    }
    foreach ($candidates as $candidate) {
        if (!filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return true;                              /* private, reserved, or not an address at all */
        }
        /* PHP's own filter misses several ranges we must still refuse:
           carrier-grade NAT and multicast for IPv4, and multicast plus the
           forms that hide an IPv4 address inside an IPv6 one (#2111). */
        if (_ihymnsAddressFilterVarMisses($candidate)) {
            return true;
        }
    }
    return false;
}

/**
 * ELI5: are these two IP texts the same address? Compared as raw bytes, so capitals,
 * zero-padding and an IPv6 spelling of one address all count as equal. (#2111)
 */
function ihymnsSameAddress(string $a, string $b): bool
{
    $pa = @inet_pton($a);
    $pb = @inet_pton($b);
    return $pa !== false && $pb !== false && $pa === $pb;
}

/**
 * One spelling for a host NAME, so every comparison and every lookup sees the same text (#2111).
 *
 * ELI5: "Ihymns.App.", "ihymns.app" and "IHYMNS.APP" are one place. A name with
 * accents ("bücher.example") is also written in a plain-letters form
 * ("xn--bcher-kva.example") — curl always uses that plain form. This function
 * turns any spelling into that one canonical form, so a check, a lookup, a pin
 * and a comparison all talk about the same thing.
 *
 * WHAT IT DOES: trims spaces, removes ONE trailing dot (a name written with a
 * final dot means the same place; two dots is not a valid name and is left alone
 * so it fails), lower-cases, and converts a non-ASCII name with idn_to_ascii().
 * It leaves square brackets and percent signs alone (other functions judge those).
 *
 * @param string $host A host as typed or as parse_url() gave it.
 * @return string|null The canonical host, or null when the name has non-ASCII
 *                     letters and cannot be converted (no `intl`, or invalid):
 *                     the caller must REFUSE it, never guess.
 */
function ihymnsNormalizeHostName(string $host): ?string
{
    $host = trim($host);
    if ($host !== '' && substr($host, -1) === '.') {
        $host = substr($host, 0, -1);
    }
    if (preg_match('/[^\x00-\x7F]/', $host) === 1) {
        if (!function_exists('idn_to_ascii')) {
            return null;
        }
        $ascii = @idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if (!is_string($ascii) || $ascii === '') {
            return null;
        }
        $host = $ascii;
    }
    return strtolower($host);
}

/**
 * Look a host up, judge every address it leads to, and hand back both the
 * verdict and the addresses that were judged. (#2111)
 *
 * ELI5: "where does this name really go, and is any of it somewhere we must
 * not go?" — plus the list of places, so a caller can connect to one of the
 * very places that was just checked.
 *
 * WHY A CALLER MAY WANT THE ADDRESSES ("pinning"): a name can be made to give a
 * safe answer the first time it is looked up and a dangerous one a moment later
 * (this trick is called DNS rebinding). If a caller checks the name and then
 * lets curl look it up AGAIN to connect, curl may get the dangerous answer. The
 * webhook sender avoids that by telling curl to use one of the addresses
 * returned here (CURLOPT_RESOLVE), so the address it connects to is an address
 * that was checked. The other callers (CueRCode, IntApps, the Internet Archive
 * client) only need the yes/no answer and use ihymnsHostResolvesPrivate().
 *
 * DETAIL: the host is first normalised (F-1: an IPv6 literal's `[...]` brackets
 * are stripped, and a numeric IPv4 literal like `0x7f000001` or `2130706433` is
 * decoded to its dotted-quad form) so it is judged the SAME way curl would
 * actually reach it. A literal IP host is treated as already looked up (no DNS
 * at all). A hostname is looked up for IPv4 A records (`gethostbynamel()`) and
 * IPv6 AAAA records (`dns_get_record()`, best-effort — a DNS hiccup here
 * degrades to "no AAAA records found", never a fatal). ANY address in the list
 * that ihymnsAddressIsPrivate() refuses makes 'private' true.
 *
 * A host that cannot be looked up (a typo, a DNS outage) gives 'private' false
 * and an EMPTY address list. ihymnsHostResolvesPrivate() reports that as "not
 * private" — see its own doc-block for why. A caller that needs an address to
 * connect to (the webhook sender) must treat an empty list as a refusal itself.
 *
 * @param string $host Hostname or literal IP, optionally IPv6-bracketed or a
 *                     numeric IPv4 literal (F-1).
 * @return array{private:bool, ips:list<string>} 'ips' holds each address that
 *         was judged, duplicates removed, in lookup order (IPv4 first).
 */
function ihymnsHostCheck(string $host): array
{
    /* An IPv6 "zone id" — the "%interface" suffix, as in [::1%25lo0] or fe80::1%en0 —
       is refused outright (#2111, second review, 2026-09-14).

       ELI5: a percent sign never belongs in a real internet address, so anything
       carrying one is treated as private instead of being guessed at.

       Why: the "%25" survives parse_url(), so the text stops being a valid IP address.
       It used to fall through to a DNS lookup, find nothing, and come back "not
       private". An independent review then proved curl really connects through it —
       http://[::1%25lo]:PORT/ reached this server's own loopback — and the same trick
       reaches link-local addresses and fd00:ec2::254. A zone id only means something
       on the local network segment, so no legitimate outbound service needs one.
       The webhook copy this file replaced (webhookIpIsPublic(), deleted in #2111)
       already refused every zone-id form, so this also keeps the shared check at
       least as strict as that copy was.

       IT ALSO CLOSES A SECOND ROUTE — do not narrow this to zone ids only. curl decodes
       a percent-encoded host NAME, so "%31%32%37.0.0.1" means 127.0.0.1 and
       "loc%61lhost" means localhost. Before this refusal the guard answered "not
       private" for both, and a third review (2026-09-14) proved curl reached this
       server's own loopback through each of them, on libcurl 8.14 and 8.22. Refusing
       any "%" closes both routes at once. Do not narrow it — for example to IPv6
       literals only, to "%25" only, to a "%" after the first character, to one
       dot-separated part of the name, or to escapes written in one letter case.
       Each of those reopens the second route for some spelling. Reviews on
       2026-09-14 showed curl reaching loopback through "%3127.0.0.1", "127.0.0.%31",
       "127.%30.0.1" and "127%2E0%2E0%2E1", each slipping past one of those narrowings
       while the test rows of the time stayed green. (Corrected twice: this comment
       first claimed two rows caught every narrowing, then that four did.) The test
       now GENERATES its rows (a-2111-24): it percent-encodes each character of two
       loopback spellings in turn, in lower- and upper-case hex, so a narrowing that
       depends on where the "%" sits or on its letter case turns at least one red.

       For the webhook sender this refusal matters even more: curl decodes the name,
       so the address it was told to use (keyed on the name as typed) would not
       apply, and curl would look the decoded name up for itself.

       WHAT THIS CANNOT DO: it only looks at the text it is given. A hostname that
       resolves to a private address is handled further down, by resolving it. */
    if (strpos($host, '%') !== false) {
        return ['private' => true, 'ips' => []];
    }
    $host = trim($host);
    if ($host === '') {
        return ['private' => false, 'ips' => []];
    }
    /* One trailing dot (and an international name's xn-- form) is dealt with BEFORE
       judging (#2111). "127.0.0.1." is not a valid IP text to PHP, so it used to fall
       through to a DNS lookup, find nothing, and come back "not private" — while curl
       reads it as 127.0.0.1 and connects to loopback. A name that cannot be turned
       into its plain-letters form is refused. */
    $normalised = ihymnsNormalizeHostName($host);
    if ($normalised === null) {
        return ['private' => true, 'ips' => []];
    }
    $host = $normalised;
    $host = ihymnsNormalizeHostLiteral($host);        /* F-1: [::1] -> ::1 before any classification */
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;                              /* host is already a literal IP */
    } elseif (($numericIp = _ihymnsNumericIpv4ToDotted($host)) !== null) {
        $ips[] = $numericIp;                          /* F-1 SD-1: 0x7f000001 / 2130706433 -> 127.0.0.1 */
    } else {
        $v4 = @gethostbynamel($host);                /* IPv4 A records, or false */
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        /* function_exists(): some PHP builds leave dns_get_record() out. The webhook
           sender's own lookup already allowed for that; keeping it here means moving
           webhooks onto this file cannot turn a missing function into a fatal error. */
        $aaaa = function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : false;   /* IPv6 AAAA records, best-effort */
        if (is_array($aaaa)) {
            foreach ($aaaa as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string)$rec['ipv6'];
                }
            }
        }
    }
    $ips = array_values(array_unique($ips));
    foreach ($ips as $ip) {
        if (ihymnsAddressIsPrivate($ip)) {
            return ['private' => true, 'ips' => $ips];   /* one bad address refuses the whole host */
        }
    }
    return ['private' => false, 'ips' => $ips];
}

/**
 * ELI5: does this hostname (or literal IP) lead to a private/internal
 * address? WHY: an admin-typed outbound base URL is trusted input from a
 * privileged operator, but "trusted" still isn't "immune to a typo or a
 * compromised admin account" — resolving the host first means the check
 * looks at where the request would ACTUALLY go, not just what the text
 * says.
 *
 * Detail: this is the yes/no form of ihymnsHostCheck() above, which does all
 * the work (normalising the host, looking it up, and judging every address with
 * ihymnsAddressIsPrivate()). ANY resolved address landing in a private (RFC 1918
 * / RFC 4193) or reserved (loopback, link-local — which is what covers the
 * 169.254.169.254 cloud-metadata address — multicast, …) range makes this
 * return true.
 *
 * An UNRESOLVABLE host (a typo, a DNS outage) returns false — "not
 * private" — deliberately: this function only ever TIGHTENS a host that a
 * caller's own scheme/shape checks already let through; it is not the only
 * gate, so it fails toward "let the real HTTP attempt fail on its own
 * terms" rather than masking an unrelated typo as a security refusal.
 *
 * WHAT THIS DOES NOT DO: it does not fix the address curl will use. A caller
 * that checks a name here and then lets curl look the name up again can, in
 * principle, be given a different answer the second time. That is acceptable
 * for the admin-configured services that use this function; a caller dialling
 * a URL that an outside party supplied should use ihymnsHostCheck() and connect
 * to one of the addresses it returns, as the webhook sender does.
 *
 * @param string $host Hostname or literal IP, optionally IPv6-bracketed or a
 *                      numeric IPv4 literal (F-1). Case doesn't matter —
 *                      comparison here is value-based via filter_var(),
 *                      never a string comparison.
 * @return bool True if the host (or any of its resolved addresses) is
 *              private/reserved.
 */
function ihymnsHostResolvesPrivate(string $host): bool
{
    $check = ihymnsHostCheck($host);
    /* FAIL CLOSED (#2111): a non-empty host that gave no address at all is refused.
       Before, "cannot look it up" meant "not private", which let a spelling PHP could
       not read but curl could (such as "127.0.0.1.") straight through. The cost is that
       a typo or a DNS outage is now refused here instead of failing later at connect:
       the request would have failed anyway. */
    return $check['private'] || ($check['ips'] === [] && trim($host) !== '');
}
