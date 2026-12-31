<?php

declare(strict_types=1);

/**
 * iHymns — Cloudflare's published network ranges
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the list of addresses Cloudflare connects from. The visitor address
 * headers Cloudflare adds are only used when the connection comes from one of
 * these.
 *
 * Source: https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6
 * Fetched: 2026-12-30. Cloudflare changes this list rarely; when it does,
 * replace both halves from those two pages and update the date above.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

const IHYMNS_CLOUDFLARE_RANGES = [
    /* IPv4 */
    '173.245.48.0/20',
    '103.21.244.0/22',
    '103.22.200.0/22',
    '103.31.4.0/22',
    '141.101.64.0/18',
    '108.162.192.0/18',
    '190.93.240.0/20',
    '188.114.96.0/20',
    '197.234.240.0/22',
    '198.41.128.0/17',
    '162.158.0.0/15',
    '104.16.0.0/13',
    '104.24.0.0/14',
    '172.64.0.0/13',
    '131.0.72.0/22',
    /* IPv6 */
    '2400:cb00::/32',
    '2606:4700::/32',
    '2803:f800::/32',
    '2405:b500::/32',
    '2405:8100::/32',
    '2a06:98c0::/29',
    '2c0f:f248::/32',
];

/** The address as bytes. Callers pass a value already known to be an address. */
function _ihymnsAddressBytes(string $ip): string
{
    return (string)inet_pton($ip);
}

/**
 * Is this address one of Cloudflare's? An IPv4 address written in its IPv6 form
 * (::ffff:a.b.c.d) is judged as the IPv4 address. Anything that is not an
 * address answers no.
 *
 * @link https://www.php.net/manual/en/function.inet-pton.php
 */
function ihymnsIsCloudflareAddress(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $packed = _ihymnsAddressBytes($ip);
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $packed = substr($packed, 12);
    }
    static $ranges = null;
    if ($ranges === null) {
        $ranges = [];
        foreach (IHYMNS_CLOUDFLARE_RANGES as $range) {
            [$base, $bits] = explode('/', $range);
            $ranges[] = [_ihymnsAddressBytes($base), (int)$bits];
        }
    }
    foreach ($ranges as [$base, $bits]) {
        if (strlen($base) !== strlen($packed)) {
            continue;
        }
        $bytes = intdiv($bits, 8);
        $rest  = $bits % 8;
        if (substr($packed, 0, $bytes) !== substr($base, 0, $bytes)) {
            continue;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        if ((ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask)) {
            return true;
        }
    }
    return false;
}
