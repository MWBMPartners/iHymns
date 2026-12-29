<?php
/**
 * iHymns - the address services are called from ONE place only (#2434 step 1, rules #22 / #34 / #49)
 * ============================================================================
 * ELI5: only includes/places_client.php may talk to Photon or Nominatim. This reads every PHP and JS file
 * from the tree and fails if any other file names those hosts or opens its own web connection for the
 * places endpoint; and the places endpoint must limit each person and send the typing/find mode through.
 */
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }
$strip = static fn(string $s): string => (string)preg_replace('~/\*.*?\*/|(?<![:\'"\\\\])//[^\n]*|^\s*\*[^\n]*~sm', '', $s);

$core = realpath($web . '/includes/places_client.php');
$hosts = ['photon.komoot.io', 'nominatim.openstreetmap.org'];
$offenders = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $fi) {
    $p = $fi->getPathname();
    if (!$fi->isFile() || !preg_match('/\.(php|js)$/', $p) || str_contains($p, '/vendor/') || realpath($p) === $core) { continue; }
    $code = $strip((string)file_get_contents($p));
    foreach ($hosts as $h) { if (stripos($code, $h) !== false) { $offenders[] = substr($p, strlen($web) + 1) . " ($h)"; } }
}
ok($offenders === [], 'no file outside includes/places_client.php names Photon or Nominatim: ' . implode(', ', $offenders));

$api = $strip((string)file_get_contents($web . '/manage/places-api.php'));
ok(!preg_match('/curl_init|file_get_contents\(\s*[\'"]http|stream_context_create/', $api), 'the places endpoint opens no web connection of its own');
ok(str_contains($api, "enforceReadRateLimit('places_search'") && str_contains($api, 'placesLimiterKey($placesUid)'), 'the places endpoint limits each signed-in person (30 a minute)');
ok(preg_match('/PLACES_USER_PER_MIN\s*=\s*30\b/', $api) === 1, 'the per-person limit is 30 a minute');
ok(str_contains($api, "'find'") && str_contains($api, '$mode'), 'the endpoint passes the typing/find mode to the core');
ok(preg_match('/enforceReadRateLimit\(.*\n.*placesSearch\(/s', $api) === 1, 'the person is limited BEFORE any outside search');

$c = (string)file_get_contents($core);
$cc = $strip($c);
/* the typing path must not mention Nominatim: the suggest branch is the else of the find branch */
ok(preg_match("/if \(\\\$mode === 'find'\) \{.*?placesNominatimGate.*?\} else \{\s*\\\$results = placesFetchPhoton/s", $cc) === 1, 'Nominatim is reachable only inside the find branch, through the one-a-second gate');
ok(substr_count($cc, 'placesFetchNominatim(') === 2 /* definition + the one call in placesNominatimCall */, 'placesFetchNominatim has exactly one caller');
ok(preg_match('/GET_LOCK/', $cc) === 1 && str_contains($cc, 'PLACES_NOMINATIM_GAP_US'), 'the shared one-a-second lock is in place');
ok(str_contains($cc, 'ihymnsHostResolvesPrivate(') && !preg_match('/FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE/', $cc), 'the shared address check is used and not re-forked (rule #49)');
ok(!preg_match('/return \[\'results\' => \[\], \'ok\' => true\]/', $cc) , 'no path returns an empty "ok" without a service answer');
/* the endpoint is built from the tested pure rules, not from copies of them */
ok(str_contains($api, 'placesRequestMode($_GET[\'mode\']'), 'the endpoint takes its mode from placesRequestMode() (typing can never become "find")');
ok(str_contains($api, 'placesSearchResponse($query, $mode, $found)'), 'the endpoint builds its answer with placesSearchResponse() (unavailable is reported honestly)');
ok(substr_count($api, 'placesLimiterKey($placesUid)') === 2, 'both limits (search and find) use the per-person bucket key');
ok(preg_match('/session_write_close\(\).*enforceReadRateLimit\(\'places_search\'/s', $api) === 1, 'the session is released before the (possibly slow) search');
ok(str_contains($api, "enforceReadRateLimit('places_find'") && preg_match('/PLACES_FIND_PER_MIN\s*=\s*5\b/', $api) === 1, 'the thorough search has its own limit of 5 a minute');
ok(preg_match('/if \(!placesFindLockAcquire\(\$findDb, \$placesUid\)\) \{\s*http_response_code\(429\);[^}]*find_in_progress[^}]*exit;\s*\}/s', $api) === 1, 'only one thorough search at a time per person: a refused turn answers 429 find_in_progress and stops (the result of the lock is acted on)');
ok(preg_match('/\} finally \{\s*if \(\$findDb !== null\) \{ placesFindLockRelease\(\$findDb, \$placesUid\); \}/s', $api) === 1, 'the person\'s thorough-search turn is always released (in a finally)');
ok(strpos($api, 'placesFindLockAcquire(') < strpos($api, "enforceReadRateLimit('places_find'"), 'an "already running" refusal is decided BEFORE the 5-a-minute limit is used');
ok(preg_match('/GET_LOCK\(\?, 0\)/', $cc) === 1, 'the per-person lock never waits (GET_LOCK with 0 seconds)');
ok(preg_match('/if \(placesNominatimBackedOff\(\$cacheDir\)\) \{ return \[\x27results\x27 => \[\], \x27ok\x27 => false\]; \}\s*if \(!placesNominatimCanRememberBackoff\(\$cacheDir\)\) \{.*?return \[\x27results\x27 => \[\], \x27ok\x27 => false\];\s*\}\s*\$results = \$db instanceof/s', $cc) === 1, 'the back-off AND the "can a back-off be remembered" checks both come BEFORE queueing for the one-a-second turn');
$pl = strpos($api, "enforceReadRateLimit('places_search'"); $pa = strpos($api, 'placesFindLockAcquire('); $pf = strpos($api, "enforceReadRateLimit('places_find'"); $ps = strpos($api, 'placesSearch(');
ok($pl !== false && $pa !== false && $pf !== false && $ps !== false && $pl < $pa && $pa < $pf && $pf < $ps, 'order: per-person search limit, then the person\'s one-at-a-time turn, then the 5-a-minute find limit, then the search itself'); 
/* the test-only local-server base must never be switched on by any file of the product */
$defs = [];
$it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname($web), FilesystemIterator::SKIP_DOTS));
foreach ($it2 as $fi) {
    $p = $fi->getPathname();
    if (!$fi->isFile() || !preg_match('/\.php$/', $p) || str_contains($p, '/vendor/') || str_contains($p, '/node_modules/')) { continue; }
    $code = $strip((string)file_get_contents($p));
    if (preg_match('/\bdefine\(\s*[\x27"]IHYMNS_PLACES_(ALLOW_)?TEST_BASE|\bconst\s+IHYMNS_PLACES_(ALLOW_)?TEST_BASE/i', $code)) { $defs[] = substr($p, strlen(dirname($web)) + 1); }
}
ok($defs === [], 'no file of the product defines the test-only address-service base: ' . implode(', ', $defs));
ok(preg_match('/function placesTestBase\(\): \?string\s*\{\s*if \(!defined\(\x27IHYMNS_PLACES_ALLOW_TEST_BASE\x27\) \|\| constant\(\x27IHYMNS_PLACES_ALLOW_TEST_BASE\x27\) !== true\) \{ return null; \}/s', $cc) === 1 && str_contains($cc, '127\\.0\\.0\\.1'), 'the test-only base needs the explicit allow constant and only ever points at 127.0.0.1');
/* the real transport: the private-address answer is acted on, and the size cap function is the one curl uses */
ok(preg_match('/if \(ihymnsHostResolvesPrivate\(\$host\)\) \{ return null; \}.*curl_init\(\)/s', $cc) === 1, 'a private address stops the call before curl is even opened');
ok(str_contains($cc, 'placesCapWrite($buf, $chunk, $cap)'), 'the real transport uses the tested size-cap function');
ok(str_contains($cc, 'GET_LOCK') && preg_match('/catch \(\\\\Throwable \$e\) \{\s*error_log\(\'\[places_client\/gate\][^}]*return null;/', $cc) === 1 && preg_match('/if \(!\$got\) \{ return null; \}\s*\$start = microtime\(true\);\s*try \{\s*return \$call\(\);/', $cc) === 1, 'no turn, or a broken lock, means no call');
echo "places outbound guard: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
