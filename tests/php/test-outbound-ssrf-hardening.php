<?php

declare(strict_types=1);

/**
 * iHymns — Outbound guard hardening (#2111 follow-up: review of e1d7cd00)
 *
 * ELI5: an independent review found gaps in the outbound-address guard that were
 * already there before. This file pins each one shut:
 *   1. "127.0.0.1." (a final dot) was judged "not private" while curl dials loopback.
 *   2. International names ("bücher.example") were pinned under the wrong spelling, so curl ignored the pin.
 *   3. "ihymns.app." or capitals dodged the "is this our own site / per-host cap" checks.
 *   4. fec0::/10 and 192.88.99.0/24 were not in the refused ranges.
 *   5. A server proxy setting could route a request around the checked address.
 *
 * Each section says how it was proven able to fail (rule #34): the mutations were
 * run by hand against a copy of the real source — see the commit message.
 *
 *   php tests/php/test-outbound-ssrf-hardening.php
 *
 * Exit status 0 = all pass, 1 = at least one failure.
 */

require_once __DIR__ . '/lib/test_server.php';

$repo = dirname(__DIR__, 2);
$inc  = $repo . '/appWeb/public_html/includes';
$failures = 0;
$passes = 0;
function chk(string $label, bool $cond): void
{
    global $failures, $passes;
    if ($cond) { $passes++; return; }
    $failures++;
    echo "  FAIL  {$label}\n";
}

require_once $inc . '/webhooks.php';        /* also loads network_guard.php */
require_once $inc . '/webhook_admin.php';

/* ---- (1) trailing dot on an IP literal, and fail-closed ---- */
foreach (['127.0.0.1.', '169.254.169.254.', '10.0.0.1.', '::1.', 'localhost.'] as $h) {
    chk("(1) ihymnsHostResolvesPrivate('{$h}') is true", ihymnsHostResolvesPrivate($h));
    chk("(1) ihymnsHostCheck('{$h}') is private", ihymnsHostCheck($h)['private'] === true);
}
chk("(1) a public literal with a final dot is judged as that address",
    ihymnsHostCheck('8.8.8.8.') === ['private' => false, 'ips' => ['8.8.8.8']]);
chk("(1) a name that cannot be looked up is refused by the yes/no answer (fail closed)",
    ihymnsHostResolvesPrivate('this-host-does-not-exist-ihymns-test.invalid') === true);
chk("(1) an empty host stays 'not private' (nothing to look up)", ihymnsHostResolvesPrivate('') === false);
chk("(1) two final dots are not collapsed into a valid host (refused)", ihymnsHostResolvesPrivate('127.0.0.1..') === true);
chk("(1) the webhook wrapper refuses '127.0.0.1.' as private", webhookCheckTargetHost('127.0.0.1.', false)['err'] === 'private_ip');
chk("(1) ... even with the loopback carve-out requested for it, the carve-out is the caller's own exact-host test, so the wrapper still lets a real loopback host through",
    webhookCheckTargetHost('127.0.0.1', true)['err'] === '');

/* The documented local-test knobs still skip the check: each client only calls the
   yes/no answer when its knob is off. Prove that wiring from the source. */
foreach (['cuercode_client.php', 'intapps_client.php', 'ia_client.php'] as $f) {
    $src = (string)file_get_contents($inc . '/' . $f);
    chk("(1) {$f} still skips the guard only behind its allow_loopback knob",
        preg_match('/!\$allowLoopback\s*&&\s*ihymnsHostResolvesPrivate\(/', $src) === 1);
}

/* ---- (2)+(3) one canonical host spelling ---- */
$bu = "b\xc3\xbccher.example";
chk("(2) ihymnsNormalizeHostName converts an international name to xn-- form", ihymnsNormalizeHostName($bu) === 'xn--bcher-kva.example');
chk("(2) ... also with capitals and a final dot", ihymnsNormalizeHostName("B\xc3\x9cCHER.Example.") === 'xn--bcher-kva.example');
chk("(3) lower-case and ONE trailing dot", ihymnsNormalizeHostName('IHymns.App.') === 'ihymns.app');
chk("(3) a second trailing dot is NOT removed", ihymnsNormalizeHostName('ihymns.app..') === 'ihymns.app.');
chk("(2) a non-ASCII name that cannot be converted gives null", ihymnsNormalizeHostName("a\xe2\x80\x8e\xff") === null);

$_SERVER['HTTP_HOST'] = 'Dev.IHymns.app.';
foreach (['ihymns.app.', 'IHYMNS.APP', 'www.ihymns.app.', 'Beta.iHymns.App', 'dev.ihymns.app'] as $h) {
    chk("(3) webhookIsSelfHost('{$h}') is true", webhookIsSelfHost($h));
}
chk("(3) webhookIsSelfHost of a stranger stays false", webhookIsSelfHost('example.org.') === false);
unset($_SERVER['HTTP_HOST']);
chk("(3) saving a webhook to 'https://ihymns.app./x' is refused as our own site",
    webhookValidateTargetUrl('https://ihymns.app./x')['ok'] === false);
chk("(3) saving a webhook to 'https://IHYMNS.APP/x' is refused as our own site",
    webhookValidateTargetUrl('https://IHYMNS.APP/x')['ok'] === false);
chk("(3) the host stored on a good save is the canonical spelling",
    (webhookValidateTargetUrl('https://8.8.8.8./x')['host'] ?? '') === '8.8.8.8');
chk("(2) saving an international name whose plain form cannot resolve is refused, not accepted",
    webhookValidateTargetUrl('https://' . $bu . '/x')['ok'] === false);

/* webhookPerHostActiveCount needs a database; check its source for the shared helper. */
$adminSrc = (string)file_get_contents($inc . '/webhook_admin.php');
$fnBody = substr($adminSrc, (int)strpos($adminSrc, 'function webhookPerHostActiveCount'), 700);
chk("(3) webhookPerHostActiveCount normalises the host through the shared helper before querying",
    str_contains($fnBody, 'ihymnsNormalizeHostName($host)'));

/* ---- (4) ranges ---- */
foreach (['fec0::1', 'feff::1', 'fec0:0:0:1::5', '192.88.99.1', '192.88.99.255'] as $ip) {
    chk("(4) ihymnsAddressIsPrivate('{$ip}') is true", ihymnsAddressIsPrivate($ip));
}
foreach (['192.88.98.1', '192.88.100.1', '2001:4860:4860::8888', '8.8.8.8'] as $ip) {
    chk("(4) ihymnsAddressIsPrivate('{$ip}') stays false (neighbouring public address)", !ihymnsAddressIsPrivate($ip));
}

/* ---- (5) no proxy on any outbound call: derived from the tree ---- */
$guarded = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS)) as $fi) {
    if (!$fi->isFile() || $fi->getExtension() !== 'php' || str_contains($fi->getPathname(), '/lib/pdf/')) { continue; }
    $src = (string)file_get_contents($fi->getPathname());
    if ($fi->getFilename() !== 'network_guard.php'
        && preg_match('/\bihymnsHostCheck\(|\bihymnsHostResolvesPrivate\(|\bwebhookCheckTargetHost\(/', preg_replace('#/\*.*?\*/#s', '', $src) ?? '')
        && str_contains($src, 'curl_setopt_array')) {
        $guarded[] = $fi->getPathname();
    }
}
chk('(5) the tree scan found the five outbound clients (webhooks, cuercode, intapps, ia, places_client)', count($guarded) === 5);
foreach ($guarded as $path) {
    $code = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($path));
    $n = basename($path);
    chk("(5) {$n} sets CURLOPT_PROXY to ''", preg_match("/CURLOPT_PROXY\s*=>\s*''/", $code) === 1);
    chk("(5) {$n} sets CURLOPT_NOPROXY to '*'", preg_match("/CURLOPT_NOPROXY\s*=>\s*'\*'/", $code) === 1);
}

/* ---- (6) real curl, against a throwaway local server ---- */
function oshServer(string $dir, int $port): mixed
{
    file_put_contents($dir . '/index.php', '<?php echo "HIT";');
    $proc = testServerStart([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']]);
    if (!is_resource($proc)) { return null; }
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.1);
        if ($s) { fclose($s); return $proc; }
        usleep(100000);
    }
    testServerStop($proc);
    return null;
}
function oshCurl(string $url, array $extra = []): array
{
    $c = curl_init();
    curl_setopt_array($c, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'] + $extra);
    $body = curl_exec($c);
    return ['body' => $body, 'errno' => curl_errno($c), 'ip' => (string)curl_getinfo($c, CURLINFO_PRIMARY_IP)];
}
$tmp = sys_get_temp_dir() . '/ihymns_osh_' . bin2hex(random_bytes(4));
mkdir($tmp);
$port = random_int(20000, 40000);
$proc = oshServer($tmp, $port);
if ($proc === null || !function_exists('curl_init')) {
    echo "  NOT RUN  (6) real-curl checks: could not start the local PHP server or curl is missing\n";
} else {
    /* The premise: curl itself connects to loopback for a final-dot IP literal. */
    $r = oshCurl("http://127.0.0.1.:{$port}/");
    $premise = $r['body'] === 'HIT' && $r['ip'] === '127.0.0.1';
    if (!$premise) {
        echo "  NOT RUN  (6a) this curl does not connect to '127.0.0.1.', so the live trailing-dot exploit cannot be shown here\n";
    } else {
        chk("(6a) real curl DOES reach loopback through 'http://127.0.0.1.:PORT/' (the exploit is real) ...", true);
        chk("(6a) ... and the guard refuses that very host", ihymnsHostResolvesPrivate('127.0.0.1.') === true);
    }
    /* A pin on the plain-letters name is honoured; a pin on the UTF-8 name is not. */
    $asciiHost = 'xn--bcher-kva.example';
    $good = oshCurl("http://{$asciiHost}:{$port}/", [CURLOPT_RESOLVE => ["{$asciiHost}:{$port}:127.0.0.1"]]);
    chk("(6b) a pin keyed on the xn-- name is honoured: curl dialled the pinned address", $good['body'] === 'HIT' && $good['ip'] === '127.0.0.1');
    chk("(6b) the dialled address matches the pin by the helper the sender uses", ihymnsSameAddress($good['ip'], '127.0.0.1'));
    $bad = oshCurl("http://{$bu}:{$port}/", [CURLOPT_RESOLVE => ["{$bu}:{$port}:127.0.0.1"]]);
    chk("(6b) a pin keyed on the UTF-8 name is IGNORED by curl (why the sender must pin the xn-- name)", $bad['body'] !== 'HIT');
    /* The rebuilt dial URL carries the canonical host, so the pin applies. */
    $parts = parse_url("http://{$bu}:{$port}/p?q=1");
    chk("(6b) webhookRebuildUrlWithHost dials the xn-- host", webhookRebuildUrlWithHost($parts, 'xn--bcher-kva.example') === "http://xn--bcher-kva.example:{$port}/p?q=1");
    $re = oshCurl(webhookRebuildUrlWithHost($parts, $asciiHost), [CURLOPT_RESOLVE => ["{$asciiHost}:{$port}:127.0.0.1"]]);
    chk("(6b) end to end with the rebuilt URL: connected to the pinned address", $re['body'] === 'HIT' && $re['ip'] === '127.0.0.1');
    chk("(6c) ihymnsSameAddress notices a different address", ihymnsSameAddress('127.0.0.1', '10.0.0.1') === false);
    chk("(6c) ihymnsSameAddress equates an IPv6 spelling of one address", ihymnsSameAddress('::1', '0:0:0:0:0:0:0:1'));
    testServerStop($proc);
}
@unlink($tmp . '/index.php');
@rmdir($tmp);
echo "  NOT RUN  (6d) webhookHttpPost end to end through the loopback carve-out: it reads the webhook_allow_loopback setting from the database, which this test does not have; the post-request address check is covered by source-text rows below\n";

$wh = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($inc . '/webhooks.php'));
chk("(6d) webhookHttpPost reads CURLINFO_PRIMARY_IP and refuses a mismatch", str_contains($wh, 'CURLINFO_PRIMARY_IP') && str_contains($wh, "'pin_mismatch'") && str_contains($wh, 'ihymnsSameAddress($primaryIp, $pinIp)'));
chk("(6d) webhookHttpPost pins on the canonical host it dialled", str_contains($wh, 'CURLOPT_URL            => $dialUrl') && str_contains($wh, '$host . \':\' . $port . \':\' . $pinIp'));

echo "\n{$passes} passed, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
