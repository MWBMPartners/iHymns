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
ok(str_contains($api, "enforceReadRateLimit('places_search'") && str_contains($api, "'uid:'"), 'the places endpoint limits each signed-in person (30 a minute)');
ok(preg_match('/PLACES_USER_PER_MIN\s*=\s*30\b/', $api) === 1, 'the per-person limit is 30 a minute');
ok(str_contains($api, "'find'") && str_contains($api, '$mode'), 'the endpoint passes the typing/find mode to the core');
ok(preg_match('/enforceReadRateLimit\(.*\n.*placesSearch\(/s', $api) === 1, 'the person is limited BEFORE any outside search');

$c = (string)file_get_contents($core);
$cc = $strip($c);
/* the typing path must not mention Nominatim: the suggest branch is the else of the find branch */
ok(preg_match("/if \(\\\$mode === 'find'\) \{.*?placesNominatimGate.*?\} else \{\s*\\\$results = placesFetchPhoton/s", $cc) === 1, 'Nominatim is reachable only inside the find branch, through the one-a-second gate');
ok(substr_count($cc, 'placesFetchNominatim(') === 2 /* definition + the one call in the gate closure */, 'placesFetchNominatim has exactly one caller');
ok(preg_match('/GET_LOCK/', $cc) === 1 && str_contains($cc, 'PLACES_NOMINATIM_GAP_US'), 'the shared one-a-second lock is in place');
ok(str_contains($cc, 'ihymnsHostResolvesPrivate(') && !preg_match('/FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE/', $cc), 'the shared address check is used and not re-forked (rule #49)');
ok(!preg_match('/return \[\'results\' => \[\], \'ok\' => true\]/', $cc) , 'no path returns an empty "ok" without a service answer');
echo "places outbound guard: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
