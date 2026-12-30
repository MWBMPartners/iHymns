<?php

declare(strict_types=1);

/**
 * The visitor address written to the activity log: harden visitor address
 * logging. The Cloudflare address headers are used only on a connection from a
 * published Cloudflare range (includes/cloudflare_ranges.php).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * No database is needed. Each request is run in its own PHP process, because the
 * resolver remembers its first answer for the whole request.
 */

$root = dirname(__DIR__, 2);
$inc  = $root . '/appWeb/public_html/includes';

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "FAIL: {$name}\n";
}

require $inc . '/cloudflare_ranges.php';

/** The address $offset away from $packed, as text, or null past either end. */
function stepAddress(string $packed, int $offset): ?string
{
    for ($i = strlen($packed) - 1; $i >= 0; $i--) {
        $v = ord($packed[$i]) + $offset;
        $packed[$i] = chr(($v + 256) % 256);
        if ($v >= 0 && $v <= 255) { return (string)inet_ntop($packed); }
    }
    return null;
}

/** First and last address of a range, packed. */
function rangeEnds(string $range): array
{
    [$base, $bits] = explode('/', $range);
    $first = (string)inet_pton($base);
    $last  = $first;
    for ($bit = (int)$bits; $bit < strlen($first) * 8; $bit++) {
        $last[intdiv($bit, 8)] = chr(ord($last[intdiv($bit, 8)]) | (0x80 >> ($bit % 8)));
    }
    return [$first, $last];
}

/* Which addresses sit inside some range, worked out without the code under test. */
function inAnyRange(string $ip): bool
{
    $p = (string)inet_pton($ip);
    foreach (IHYMNS_CLOUDFLARE_RANGES as $range) {
        [$first, $last] = rangeEnds($range);
        if (strlen($first) === strlen($p) && strcmp($p, $first) >= 0 && strcmp($p, $last) <= 0) { return true; }
    }
    return false;
}

/* Every listed range, both ends and the address either side of it. */
ok('the list has both address families', count(IHYMNS_CLOUDFLARE_RANGES) >= 2
    && preg_grep('/:/', IHYMNS_CLOUDFLARE_RANGES) !== [] && preg_grep('/\./', IHYMNS_CLOUDFLARE_RANGES) !== []);
foreach (IHYMNS_CLOUDFLARE_RANGES as $range) {
    [$first, $last] = rangeEnds($range);
    ok("{$range}: first address", ihymnsIsCloudflareAddress((string)inet_ntop($first)));
    ok("{$range}: last address", ihymnsIsCloudflareAddress((string)inet_ntop($last)));
    foreach ([stepAddress($first, -1), stepAddress($last, 1)] as $near) {
        if ($near !== null) {
            ok("{$range}: neighbour {$near}", ihymnsIsCloudflareAddress($near) === inAnyRange($near));
        }
    }
}
ok('IPv4 in IPv6 form is judged as IPv4', ihymnsIsCloudflareAddress('::ffff:104.16.0.1'));
ok('not an address', !ihymnsIsCloudflareAddress('nonsense') && !ihymnsIsCloudflareAddress(''));
ok('an ordinary address', !ihymnsIsCloudflareAddress('203.0.113.9') && !ihymnsIsCloudflareAddress('2001:db8::1'));

/** Run the real resolver as one request. */
function resolveAs(array $server, string $inc): array
{
    $code = '$_SERVER = array_merge($_SERVER, json_decode(' . var_export(json_encode($server), true) . ', true));'
          . 'require ' . var_export($inc . '/activity_log.php', true) . ';'
          . 'echo "\n@@", json_encode(activityLogResolveClientIp());';
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_log=/dev/null -r ' . escapeshellarg($code) . ' 2>/dev/null');
    $pos = strrpos($out, "\n@@");
    return $pos === false ? [] : (array)json_decode(substr($out, $pos + 3), true);
}

$headers = ['HTTP_CF_CONNECTING_IP' => '198.51.100.7', 'HTTP_CF_RAY' => 'abc-LHR'];

$r = resolveAs(['REMOTE_ADDR' => '104.16.0.1'] + $headers, $inc);
ok('from Cloudflare: visitor header used', ($r[0] ?? null) === '198.51.100.7' && ($r[2] ?? null) === 'cloudflare');

$r = resolveAs(['REMOTE_ADDR' => '2606:4700::1'] + $headers, $inc);
ok('from Cloudflare over IPv6', ($r[0] ?? null) === '198.51.100.7' && ($r[2] ?? null) === 'cloudflare');

$r = resolveAs(['REMOTE_ADDR' => '203.0.113.9'] + $headers, $inc);
ok('from elsewhere: connecting address kept', ($r[0] ?? null) === '203.0.113.9');
ok('from elsewhere: not labelled cloudflare', ($r[2] ?? null) === 'none' && ($r[3] ?? null) === null);

$r = resolveAs(['REMOTE_ADDR' => '104.16.0.1', 'HTTP_CF_CONNECTING_IP' => 'not an address', 'HTTP_CF_RAY' => 'x'], $inc);
ok('a header that is not an address is not used', ($r[0] ?? null) === '104.16.0.1');

$r = resolveAs(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.8'], $inc);
ok('the local proxy behaviour is unchanged', ($r[0] ?? null) === '198.51.100.8' && ($r[2] ?? null) === 'xff');

/* Tree-derived: only activity_log.php reads any Cloudflare header. */
$readers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    if ($f->getExtension() !== 'php' || str_contains($path, '/vendor/')) { continue; }
    if (preg_match('/HTTP_CF_[A-Z_]+/', (string)file_get_contents($path)) === 1) {
        $readers[] = substr($path, strlen($root) + 1);
    }
}
ok('only the one resolver reads the Cloudflare headers: ' . implode(', ', $readers),
    $readers === ['appWeb/public_html/includes/activity_log.php']);

echo "{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
