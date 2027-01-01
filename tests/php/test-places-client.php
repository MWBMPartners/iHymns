<?php
/**
 * iHymns - address search client behaviour (#2434 step 1)
 * ============================================================================
 * ELI5: with a pretend internet (no real calls), prove: typing never reaches Nominatim; two searches for
 * Nominatim at the same time are spaced at least a second apart; a failed search is not remembered as
 * "no results" (the next try works); a real "nothing found" is remembered only for an hour; fixed hosts only.
 *
 * Needs IHYMNS_TEST_DSN for the spacing check (a named database lock); otherwise that part prints NOT RUN.
 * Which breakages were tried (and which turned this red) are listed in the commit message.
 */

require_once __DIR__ . '/lib/test_server.php';
require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/places_client.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

/* Child mode: one Nominatim search with a stub that logs when it was called (used for the parallel check). */
if (($argv[1] ?? '') === 'child') {
    [, , $log, $dsnArg, $q] = $argv;
    $kv = []; foreach (explode(';', $dsnArg) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); $kv[$k] = $v; }
    $db = new mysqli($kv['host'] ?? '127.0.0.1', $kv['user'] ?? 'root', $kv['pass'] ?? '', '', (int)($kv['port'] ?? 3306));
    placesSetTransport(static function (string $url, string $ua) use ($log): string {
        file_put_contents($log, sprintf("%.4f\n", microtime(true)), FILE_APPEND | LOCK_EX);
        return '[]';
    });
    $dir = sys_get_temp_dir() . '/ihymns-places-child-' . getmypid();
    placesSearch($q, 5, $dir, 'ua', 'find', ['db' => $db]);
    exit(0);
}

$cache = sys_get_temp_dir() . '/ihymns-places-test-' . getmypid();
$calls = [];
$reply = static fn(string $url): ?string => null;
placesSetTransport(static function (string $url, string $ua) use (&$calls, &$reply): ?string { $calls[] = $url; return $reply($url); });
$photonBody = json_encode(['features' => [['properties' => ['name' => 'Hall', 'street' => 'High St', 'housenumber' => '4', 'postcode' => 'BT1 1AA', 'city' => 'Belfast', 'country' => 'UK'], 'geometry' => ['coordinates' => [-5.9, 54.6]]]]]);

/* 1. typing (suggest) never reaches Nominatim, even when Photon finds nothing or fails */
$reply = static fn($u) => str_contains($u, 'photon') ? '{"features":[]}' : '[]';
$calls = []; placesSearch('belfast', 5, $cache, 'ua', 'suggest');
ok(count($calls) === 1 && str_contains($calls[0], PLACES_PHOTON_HOST), 'typing asks Photon only (empty answer): ' . implode(',', $calls));
$reply = static fn($u) => null;
$calls = []; $r = placesSearch('belfast2', 5, $cache, 'ua', 'suggest');
ok(count($calls) === 1 && !str_contains($calls[0], 'nominatim') && $r['ok'] === false, 'typing never falls back to Nominatim when Photon fails');
$calls = []; placesSearch('belfast3', 5, $cache, 'ua');
ok(!array_filter($calls, static fn($u) => str_contains($u, 'nominatim')), 'the default mode never reaches Nominatim');

/* 2. a failed search is not remembered; the next try works */
$reply = static fn($u) => null;
$calls = []; $r1 = placesSearch('cardiff', 5, $cache, 'ua', 'suggest');
ok($r1['ok'] === false && $r1['results'] === [], 'a failed search reports unavailable');
$reply = static fn($u) => $GLOBALS['photonBody'];
$calls = []; $r2 = placesSearch('cardiff', 5, $cache, 'ua', 'suggest');
ok(count($calls) === 1 && $r2['ok'] === true && count($r2['results']) === 1, 'the very next try calls the service again and succeeds (failure was not cached)');
ok(($r2['results'][0]['address']['house_number'] ?? '') === '4' && ($r2['results'][0]['address']['road'] ?? '') === 'High St' && ($r2['results'][0]['address']['postcode'] ?? '') === 'BT1 1AA', 'Photon results keep house number, street and postcode');
$calls = []; placesSearch('cardiff', 5, $cache, 'ua', 'suggest');
ok($calls === [], 'a good answer is cached (no second call)');

/* 3. an honest "nothing found" is kept only 1 hour; a result list 7 days */
$reply = static fn($u) => '{"features":[]}';
placesSearch('zzzz', 5, $cache, 'ua', 'suggest');
$key = hash('sha256', 'zzzz|5|suggest'); $f = $cache . '/' . substr($key, 0, 2) . '/' . $key . '.json';
ok(is_file($f) && json_decode((string)file_get_contents($f), true) === [], 'an honest empty answer is written');
touch($f, time() - 7200);
ok(placesCacheRead($f) === null, 'an empty answer older than an hour is looked at again');
touch($f, time() - 3000);
ok(placesCacheRead($f) === [], 'an empty answer under an hour old is still used');
$key2 = hash('sha256', 'cardiff|5|suggest'); $f2 = $cache . '/' . substr($key2, 0, 2) . '/' . $key2 . '.json';
touch($f2, time() - 86400 * 3);
ok(is_array(placesCacheRead($f2)) && placesCacheRead($f2) !== [], 'an answer with results is still used after 3 days');
touch($f2, time() - 86400 * 8);
ok(placesCacheRead($f2) === null, 'an answer with results expires after 7 days');

/* 4. fixed hosts only */
ok(placesUrlAllowed(PLACES_PHOTON_URL . '?q=a') && placesUrlAllowed(PLACES_NOMINATIM_URL . '?q=a'), 'the two fixed https hosts are allowed');
ok(!placesUrlAllowed('http://photon.komoot.io/api/') && !placesUrlAllowed('https://evil.example/') && !placesUrlAllowed('https://photon.komoot.io@evil.example/') && !placesUrlAllowed('https://127.0.0.1/') && !placesUrlAllowed('https://photon.komoot.io:8443/'), 'other hosts, plain http, credentials and odd ports are refused');
$calls = []; ok(placesHttpGet('https://evil.example/x', 'ua') === null && $calls === [], 'a refused address is never even handed to the network');

/* 5. real network seam: a private address is refused by the shared guard (no stub) */
placesSetTransport(null);
ok(ihymnsHostResolvesPrivate('127.0.0.1') === true, 'the shared guard says loopback is private (the guard placesHttpGet uses)');
$src = file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/includes/places_client.php');
ok(str_contains($src, 'ihymnsHostResolvesPrivate($host)') && str_contains($src, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($src, 'CURLPROTO_HTTPS') && str_contains($src, 'PLACES_MAX_BODY_BYTES'), 'the real transport uses the shared guard, no redirects, https only, a size cap');

/* 6. two Nominatim calls at the same moment are spaced at least a second apart */
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "NOT RUN: no IHYMNS_TEST_DSN - the one-call-a-second spacing check did not run.\n";
} else {
    $log = sys_get_temp_dir() . '/ihymns-places-gap-' . getmypid() . '.log'; @unlink($log);
    $procs = [];
    foreach (['alpha', 'beta'] as $q) {
        $cmd = [PHP_BINARY, __FILE__, 'child', $log, $dsn, $q];
        $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    }
    foreach ($procs as $p) { proc_close($p); }
    $times = array_map('floatval', array_filter(explode("\n", (string)@file_get_contents($log))));
    sort($times);
    ok(count($times) === 2, 'both parallel searches reached Nominatim (got ' . count($times) . ')');
    ok(count($times) === 2 && ($times[1] - $times[0]) >= 0.98, 'the two Nominatim calls were at least one second apart: ' . (count($times) === 2 ? round($times[1] - $times[0], 3) : '?'));
    @unlink($log);
}

/* 7. the pure rules the endpoint is built from (the endpoint calls these; test-places-outbound-guard.php proves it) */
ok(placesRequestMode('find') === 'find', 'mode "find" is find');
ok(placesRequestMode(null) === 'suggest' && placesRequestMode('') === 'suggest' && placesRequestMode('FIND') === 'suggest' && placesRequestMode('suggest') === 'suggest' && placesRequestMode(['find']) === 'suggest' && placesRequestMode('find ') === 'suggest', 'anything but exactly "find" (including nothing) is the typing mode, never Nominatim');
$resp = placesSearchResponse('q', 'suggest', ['results' => [], 'ok' => false]);
ok($resp['unavailable'] === true && $resp['results'] === [] && $resp['count'] === 0, 'a failed search is reported as unavailable');
$resp = placesSearchResponse('q', 'find', ['results' => [['display_name' => 'x']], 'ok' => true]);
ok($resp['unavailable'] === false && $resp['count'] === 1 && $resp['mode'] === 'find', 'a good search is reported as available, with its count and mode');
ok(placesLimiterKey(5) !== placesLimiterKey(6) && placesLimiterKey(5) === 'uid:5' && placesLimiterKey(0) !== placesLimiterKey(7), 'two people get two separate limiter buckets');

/* 8. the reply-size cap really stops a long reply */
$b = ''; ok(placesCapWrite($b, str_repeat('a', 10), 20) === 10 && $b === str_repeat('a', 10), 'a chunk under the cap is taken');
ok(placesCapWrite($b, str_repeat('a', 11), 20) === -1, 'a chunk that takes the reply over the cap makes curl stop (-1)');

/* 11. the REAL transport (curl + the size cap) against a local test server: a stub cannot catch a broken real path.
   The test base is honoured only because THIS test defines both constants; production never does. */
ok(placesTestBase() === null, 'with no test constants defined the test base is off (production)');
define('IHYMNS_PLACES_TEST_BASE', 'http://127.0.0.1:41999');
ok(placesTestBase() === null, 'a test base without the explicit allow constant is still refused');
define('IHYMNS_PLACES_ALLOW_TEST_BASE', false);
ok(placesTestBase() === null, 'an allow constant that is not exactly true is still refused');
$sock = @stream_socket_server('tcp://127.0.0.1:0', $en, $es); $addr = $sock ? stream_socket_get_name($sock, false) : ''; $port = (int)substr((string)strrchr($addr, ':'), 1); if ($sock) { fclose($sock); }
$router = sys_get_temp_dir() . '/ihymns-places-router-' . getmypid() . '.php';
file_put_contents($router, '<?php
$q = (string)($_GET["q"] ?? "");
if ($q === "big") { header("Content-Type: application/json"); echo str_repeat("a", 3 * 1024 * 1024); return; }
if ($q === "denied") { http_response_code(403); echo "{}"; return; }
header("Content-Type: application/json");
echo json_encode(["features" => [["properties" => ["name" => "Real Hall", "city" => "Belfast"], "geometry" => ["coordinates" => [-5.9, 54.6]]]]]);');
$srv = ($port > 0 && function_exists('curl_init')) ? testServerStart([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']]) : false;
$up = false;
if ($srv) { for ($i = 0; $i < 50 && !$up; $i++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($c) { fclose($c); $up = true; } else { usleep(100000); } } }
if (!$up) {
    echo "NOT RUN: could not start a local test server (or no curl) - the real-transport checks did not run.\n";
} 
if ($up) { /* constants cannot be redefined here: the real transport runs in a child process that defines its own */
    $child = sys_get_temp_dir() . '/ihymns-places-real-' . getmypid() . '.php';
    file_put_contents($child, '<?php
require_once ' . var_export(dirname(__DIR__, 2) . '/appWeb/public_html/includes/places_client.php', true) . ';
define("IHYMNS_PLACES_ALLOW_TEST_BASE", true);
define("IHYMNS_PLACES_TEST_BASE", "http://127.0.0.1:' . $port . '");
$out = [];
$out["base"] = placesTestBase();
$small = placesFetchPhoton("hall", 5, "ua");
$out["small"] = is_array($small) && count($small) === 1 ? ($small[0]["name"] ?? "") : null;
$out["big"] = placesHttpGet(PLACES_PHOTON_URL . "?q=big", "ua");
$out["bigErrno"] = $GLOBALS["IHYMNS_PLACES_LAST_ERRNO"] ?? null;
$out["denied"] = placesHttpGet(PLACES_NOMINATIM_URL . "?q=denied", "ua");
$out["deniedStatus"] = $GLOBALS["IHYMNS_PLACES_LAST_STATUS"] ?? null;
$out["refused"] = placesHttpGet("https://evil.example/x?q=hall", "ua");
echo json_encode($out);');
    $o = []; /* error_log off: the child has no database, so the activity log's "write failed" note would sit in front of the JSON (#2497). */
    exec(escapeshellarg(PHP_BINARY) . ' -d error_log=/dev/null ' . escapeshellarg($child) . ' 2>&1', $o);
    $r = json_decode(implode("\n", $o), true);
    ok(is_array($r), 'the real-transport child ran: ' . implode(' ', $o));
    if (is_array($r)) {
        ok(($r['base'] ?? '') === 'http://127.0.0.1:' . $port, 'with both test constants the local server is the base');
        ok(($r['small'] ?? null) === 'Real Hall', 'REAL transport: a small reply comes back with its body intact (an empty transport fails here)');
        ok((array_key_exists('big', $r) && $r['big'] === null) && ($r['bigErrno'] ?? 0) === 23, 'REAL transport: a 3 MB reply is aborted by the size cap (null, curl error 23): errno ' . json_encode($r['bigErrno'] ?? null));
        ok((array_key_exists('denied', $r) && $r['denied'] === null) && ($r['deniedStatus'] ?? 0) === 403, 'REAL transport: a 403 gives null and the status 403 is recorded');
        ok((array_key_exists('refused', $r) && $r['refused'] === null), 'REAL transport: a host that is not one of the two fixed ones is still refused');
    }
    @unlink($child);
}
testServerStop($srv);
@unlink($router);

/* 9. an error object from Nominatim is a failure, not "nothing found", and is not remembered */
$dsnAll = getenv('IHYMNS_TEST_DSN') ?: '';
$connect = static function () use ($dsnAll): ?mysqli {
    if ($dsnAll === '') { return null; }
    $kv = []; foreach (explode(';', $dsnAll) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); $kv[$k] = $v; }
    return new mysqli($kv['host'] ?? '127.0.0.1', $kv['user'] ?? 'root', $kv['pass'] ?? '', '', (int)($kv['port'] ?? 3306));
};
/* 10. the one-a-second turn: no turn means NO call, a broken lock means NO call */
$neverCalled = 0;
$callFn = static function () use (&$neverCalled): array { $neverCalled++; return []; };
final class ThrowingDb extends mysqli { public function prepare(string $q): mysqli_stmt|false { throw new RuntimeException('lock query broke'); } }
$tdb = new ThrowingDb();
ok(placesNominatimGate($tdb, $callFn, 0) === null && $neverCalled === 0, 'if the lock query throws, Nominatim is NOT called');
$dbA = $connect();
if ($dbA === null) {
    echo "NOT RUN: no IHYMNS_TEST_DSN - the lock-not-obtained, Nominatim error-object and back-off checks did not run.\n";
} else {
    $dbB = $connect();
    $holder = PLACES_NOMINATIM_LOCK;
    $dbA->query("SELECT GET_LOCK('" . $holder . "', 0)")->free();
    $neverCalled = 0;
    ok(placesNominatimGate($dbB, $callFn, 0) === null && $neverCalled === 0, 'if the turn cannot be had, Nominatim is NOT called');
    $dbA->query("SELECT RELEASE_LOCK('" . $holder . "')")->free();
    ok(placesNominatimGate($dbB, $callFn, 2) === [] && $neverCalled === 1, 'when the turn is free the call is made');

    $tr = 0; $status = 0; $body = '{"error":"bad"}';
    placesSetTransport(static function (string $url, string $ua) use (&$tr, &$status, &$body): ?string { $tr++; $GLOBALS['IHYMNS_PLACES_LAST_STATUS'] = $status; return $body; });
    $c2 = sys_get_temp_dir() . '/ihymns-places-test2-' . getmypid();
    $r = placesSearch('error object', 5, $c2, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    $k = hash('sha256', 'error object|5|find'); $ff = $c2 . '/' . substr($k, 0, 2) . '/' . $k . '.json';
    ok($r['ok'] === false && !is_file($ff), 'a Nominatim {"error":...} reply is a failure and is not cached as "nothing found"');
    $body = '[]'; $status = 0;
    $r = placesSearch('error object', 5, $c2, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === true && $tr === 2, 'the next try calls Nominatim again (the error was not remembered)');
    /* back-off: a 429 stops calls for a while */
    $body = ''; $status = 429; $tr = 0;
    $r = placesSearch('too fast', 5, $c2, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === false && $tr === 1 && placesNominatimBackedOff($c2), 'a 429 from Nominatim starts a back-off');
    $body = '[]'; $status = 200;
    $r = placesSearch('another', 5, $c2, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === false && $tr === 1, 'while backing off, Nominatim is not called again');
    touch(placesNominatimBackoffFile($c2), time() - PLACES_NOMINATIM_BACKOFF_S - 5);
    $r = placesSearch('another', 5, $c2, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === true && $tr === 2, 'after the back-off period Nominatim is called again');
    exec('rm -rf ' . escapeshellarg($c2));

    /* the one-thorough-search-at-a-time lock for a person */
    ok(placesFindLockAcquire($dbA, 9001) === true, 'a person gets their thorough-search turn');
    ok(placesFindLockAcquire($dbB, 9001) === false, 'a second thorough search by the same person (another request) is refused');
    ok(placesFindLockAcquire($dbB, 9002) === true, 'a different person is not held up');
    placesFindLockRelease($dbA, 9001);
    ok(placesFindLockAcquire($dbB, 9001) === true, 'after the turn is released the person can search again (a lock never released would fail here)');
    placesFindLockRelease($dbB, 9001); placesFindLockRelease($dbB, 9002);

    /* a 403 starts the back-off just as a 429 does; a refused request holds no turn; no writable cache means no call */
    $c3 = sys_get_temp_dir() . '/ihymns-places-test3-' . getmypid();
    $tr = 0; $status = 403; $body = '';
    placesSetTransport(static function (string $url, string $ua) use (&$tr, &$status, &$body): ?string { $tr++; $GLOBALS['IHYMNS_PLACES_LAST_STATUS'] = $status; return $body === '' ? null : $body; });
    $r = placesSearch('forbidden', 5, $c3, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === false && $tr === 1 && placesNominatimBackedOff($c3), 'a 403 from Nominatim starts a back-off');
    $dbA->query("SELECT GET_LOCK('" . PLACES_NOMINATIM_LOCK . "', 0)")->free();
    $t0 = microtime(true);
    $r = placesSearch('while held', 5, $c3, 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === false && (microtime(true) - $t0) < 1.0 && $tr === 1, 'while backing off, a refused request does not even queue for the one-second turn (' . round(microtime(true) - $t0, 2) . ' s)');
    $dbA->query("SELECT RELEASE_LOCK('" . PLACES_NOMINATIM_LOCK . "')")->free();
    $tr = 0; $status = 200; $body = '[]';
    ok(placesNominatimCall('x', 5, 'ua', '/dev/null/cannot-write') === null && $tr === 0, 'no writable cache folder (and no APCu): the thorough search is refused, Nominatim is not called');
    /* the same refusal through placesSearch(): decided BEFORE the shared turn, so it neither waits for it nor calls out */
    $dbA->query("SELECT GET_LOCK('" . PLACES_NOMINATIM_LOCK . "', 0)")->free();
    $t0 = microtime(true);
    $r = placesSearch('nowhere to remember', 5, '/dev/null/cannot-write', 'ua', 'find', ['db' => $dbB, 'lockWait' => 2]);
    ok($r['ok'] === false && (microtime(true) - $t0) < 1.0 && $tr === 0, 'no way to remember a back-off: the refusal holds no turn and waits for none (' . round(microtime(true) - $t0, 2) . ' s)');
    $dbA->query("SELECT RELEASE_LOCK('" . PLACES_NOMINATIM_LOCK . "')")->free();
    /* a back-off marker removed during the same request is seen at once (PHP's remembered file facts are cleared) */
    placesNominatimStartBackoff($c3);
    ok(placesNominatimBackedOff($c3) === true, 'a fresh back-off marker is seen');
    exec('rm -f ' . escapeshellarg(placesNominatimBackoffFile($c3)));   /* removed by ANOTHER process: PHP's own unlink() would clear the cache itself */
    ok(placesNominatimBackedOff($c3) === false, 'a marker removed within the same request is no longer seen (no stale file facts)');
    /* an OLD marker is seen as expired, then ANOTHER process refreshes it: the refresh must be seen in the same request */
    touch(placesNominatimBackoffFile($c3), time() - PLACES_NOMINATIM_BACKOFF_S - 50);
    ok(placesNominatimBackedOff($c3) === false, 'an expired marker means no back-off');
    exec('touch ' . escapeshellarg(placesNominatimBackoffFile($c3)));
    ok(placesNominatimBackedOff($c3) === true, 'a marker refreshed by another process during this request is seen (stat cache cleared)');
    exec('rm -rf ' . escapeshellarg($c3));
}
exec('rm -rf ' . escapeshellarg($cache));
echo "places client: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
