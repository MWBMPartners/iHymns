<?php

declare(strict_types=1);

/**
 * iHymns — address-search client (the ONE place that talks to the outside address services)
 *
 * ELI5
 * ----
 * When someone types an address, this file asks OpenStreetMap-based services for matches.
 * Two services, two jobs:
 *   - "suggest" (while typing): Photon only. It is built for fast typing-as-you-go.
 *   - "find"    (the person pressed "Search more thoroughly"): Nominatim. It is slower and has a
 *               strict house rule of at most ONE request per second, so it is NEVER called while
 *               someone is still typing, and every call to it waits its turn (see placesNominatimGate()).
 *
 * DETAILED
 * --------
 * - Fixed https hosts only (placesUrlAllowed()), checked through the shared SSRF guard
 *   includes/network_guard.php (rule #49 — never a private copy of the range check). No redirects,
 *   no proxy, 1 MiB response cap, 3 s connect / 6 s total. Modelled on includes/cuercode_client.php.
 * - Nominatim spacing is shared by every site on the same database: a named database lock
 *   (`ihymns_nominatim`) is held while the call is made AND until a full second has passed since
 *   the call began, so two parallel searches (from any site) are spaced at least a second apart.
 *   If the lock cannot be had, the answer is "unavailable" — Nominatim is never called unthrottled.
 * - A FAILED search is never remembered. Only a real answer is cached: results for 7 days, an
 *   honest "nothing found" for 1 hour (so a typo'd or newly-added place is looked at again soon).
 * - Callers rate-limit the PERSON (enforceReadRateLimit(), see manage/places-api.php); this file
 *   limits the OUTSIDE service.
 * - No personal details are ever sent: the User-Agent is the generic iHymns contact (the caller builds it).
 *
 * @see appWeb/public_html/manage/places-api.php   the only caller (it also owns who may search)
 * @see tests/php/test-places-client.php            behaviour tests with a stubbed transport (mutation-proven)
 * @see tests/php/test-places-outbound-guard.php    tree-derived: no host called outside this file
 * @link https://operations.osmfoundation.org/policies/nominatim/   Nominatim usage policy (max 1 request/second)
 * @link https://www.php.net/manual/en/function.mysql-get-lock.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'request_log_start.php';   /* activityLogOutbound() (#2497) */

require_once __DIR__ . '/network_guard.php';

const PLACES_PHOTON_HOST      = 'photon.komoot.io';
const PLACES_NOMINATIM_HOST   = 'nominatim.openstreetmap.org';
const PLACES_PHOTON_URL       = 'https://photon.komoot.io/api/';
const PLACES_NOMINATIM_URL    = 'https://nominatim.openstreetmap.org/search';
const PLACES_SEARCH_TTL       = 86400 * 7;   /* a real answer with results: 7 days */
const PLACES_EMPTY_TTL        = 3600;        /* an honest "nothing found": 1 hour */
const PLACES_MEMORY_TTL       = 300;         /* APCu tier in front of the disk cache (#1507) */
const PLACES_CONNECT_TIMEOUT  = 3;
const PLACES_HTTP_TIMEOUT     = 6;
const PLACES_MAX_BODY_BYTES   = 1048576;     /* 1 MiB */
const PLACES_NOMINATIM_GAP_US = 1000000;     /* one second between Nominatim calls, across sites */
const PLACES_NOMINATIM_WAIT_S = 3;           /* how long a call waits for its turn (short, so web workers do not pile up) */
const PLACES_NOMINATIM_BACKOFF_S = 60;       /* after Nominatim says 403/429, leave it alone this long */
const PLACES_NOMINATIM_LOCK   = 'ihymns_nominatim';

/** Test seam: a stand-in for the network (callable(string $url, string $ua): ?string). Null = the real network. */
function placesSetTransport(?callable $transport): void
{
    $GLOBALS['IHYMNS_PLACES_TRANSPORT'] = $transport;
}

/**
 * ELI5: is this one of the two exact web addresses we are allowed to call?
 * Pure string check (https, the two fixed hosts, no username, no odd port).
 */
function placesUrlAllowed(string $url): bool
{
    $p = parse_url($url);
    if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https') { return false; }
    if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) { return false; }
    $host = strtolower((string)($p['host'] ?? ''));
    return $host === PLACES_PHOTON_HOST || $host === PLACES_NOMINATIM_HOST;
}

/**
 * TEST ONLY: the base of a local HTTP test server (http://127.0.0.1:PORT) that the real transport uses INSTEAD of the
 * two fixed hosts, so a test can run the real curl path (including the size cap). It is honoured ONLY when BOTH
 * constants are defined by the test: IHYMNS_PLACES_ALLOW_TEST_BASE === true and IHYMNS_PLACES_TEST_BASE matching
 * exactly http://127.0.0.1:<port>. Production never defines them (tests/php/test-places-outbound-guard.php fails the
 * build if any file outside tests/ does), so there the answer is always null and the fixed https hosts rule stands.
 */
function placesTestBase(): ?string
{
    if (!defined('IHYMNS_PLACES_ALLOW_TEST_BASE') || constant('IHYMNS_PLACES_ALLOW_TEST_BASE') !== true) { return null; }
    if (!defined('IHYMNS_PLACES_TEST_BASE')) { return null; }
    $b = constant('IHYMNS_PLACES_TEST_BASE');
    return (is_string($b) && preg_match('~^http://127\.0\.0\.1:[0-9]{2,5}$~', $b) === 1) ? $b : null;
}

/**
 * GET one fixed address. NULL on any failure (never throws), so callers can tell
 * "the service did not answer" (null) apart from "it answered: nothing found".
 */
function placesHttpGet(string $url, string $userAgent): ?string
{
    if (!placesUrlAllowed($url)) { return null; }
    $GLOBALS['IHYMNS_PLACES_LAST_STATUS'] = 0;   /* the HTTP status of this call (a stub may set it too) */
    $stub = $GLOBALS['IHYMNS_PLACES_TRANSPORT'] ?? null;
    if (is_callable($stub)) {
        $r = $stub($url, $userAgent);
        return is_string($r) ? $r : null;
    }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    /* Tests only: a local HTTP test server stands in for the two hosts (see placesTestBase()). Null in production. */
    $testBase = placesTestBase();
    $target   = $url;
    if ($testBase === null) {
        if (ihymnsHostResolvesPrivate($host)) { return null; }   /* the ONE shared range check (rule #49) */
    } else {
        $target = $testBase . (string)parse_url($url, PHP_URL_PATH) . '?' . (string)parse_url($url, PHP_URL_QUERY);
    }
    if (!function_exists('curl_init')) { return null; }
    $ch = curl_init();
    if ($ch === false) { return null; }
    $buf = '';
    $cap = PLACES_MAX_BODY_BYTES;
    curl_setopt_array($ch, [
        CURLOPT_URL            => $target,
        CURLOPT_PROXY          => '',
        CURLOPT_NOPROXY        => '*',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_CONNECTTIMEOUT => PLACES_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => PLACES_HTTP_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,   /* never follow a redirect (SSRF) */
        CURLOPT_PROTOCOLS      => $testBase === null ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
        /* Must be a closure that captures $buf BY REFERENCE: an arrow function copies it, so the body stayed empty and
           every real search came back "unavailable" (found by the Opus re-check of 413270b2). */
        CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$buf, $cap): int {
            return placesCapWrite($buf, $chunk, $cap);
        },
    ]);
    $sentAt = microtime(true);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    activityLogOutbound('places', $code, $sentAt);
    $GLOBALS['IHYMNS_PLACES_LAST_STATUS'] = $code;
    $GLOBALS['IHYMNS_PLACES_LAST_ERRNO']  = $errno;   /* 23 = our own size cap stopped the reply */
    return ($errno === 0 && $code === 200) ? $buf : null;
}

/**
 * ELI5: take one chunk of the reply; if the reply has grown past the cap, return -1 (which makes curl stop).
 * Pulled out of the real transport so a test can prove the cap really bites.
 */
function placesCapWrite(string &$buf, string $chunk, int $cap): int
{
    $buf .= $chunk;
    return strlen($buf) > $cap ? -1 : strlen($chunk);
}

/**
 * The mode asked for: 'find' ONLY when the request says exactly "find"; anything else (including nothing) is
 * 'suggest', so typing can never reach Nominatim by accident.
 */
function placesRequestMode(mixed $raw): string
{
    return (is_string($raw) && $raw === 'find') ? 'find' : 'suggest';
}

/** The JSON the endpoint sends back for a finished search; `unavailable` is true exactly when the service did not answer. */
function placesSearchResponse(string $query, string $mode, array $found): array
{
    return [
        'query'       => $query,
        'mode'        => $mode,
        'count'       => count($found['results'] ?? []),
        'results'     => $found['results'] ?? [],
        'unavailable' => ($found['ok'] ?? false) !== true,
    ];
}

/** The bucket name that limits ONE person (never shared between people). */
function placesLimiterKey(int $userId): string
{
    return 'uid:' . $userId;
}

/** Photon (typing). Returns null when the service did not answer properly; [] when it answered "nothing". */
function placesFetchPhoton(string $query, int $limit, string $userAgent): ?array
{
    $body = placesHttpGet(PLACES_PHOTON_URL . '?' . http_build_query(['q' => $query, 'limit' => $limit, 'lang' => 'en']), $userAgent);
    if ($body === null) { return null; }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !isset($decoded['features']) || !is_array($decoded['features'])) { return null; }
    $out = [];
    foreach ($decoded['features'] as $f) {
        $props  = is_array($f['properties'] ?? null) ? $f['properties'] : [];
        $coords = is_array($f['geometry']['coordinates'] ?? null) ? $f['geometry']['coordinates'] : [];
        /* Photon gives [lon, lat] — the opposite of most libraries; downstream wants {lat, lon}. */
        $lon = isset($coords[0]) ? (float)$coords[0] : null;
        $lat = isset($coords[1]) ? (float)$coords[1] : null;
        $name        = (string)($props['name'] ?? '');
        $displayName = placesPhotonDisplayName($props);
        if ($displayName === '') { continue; }
        $out[] = [
            'display_name' => $displayName,
            'name'         => $name !== '' ? $name : null,
            'osm_type'     => (string)($props['osm_type'] ?? ''),
            'osm_id'       => isset($props['osm_id']) ? (int)$props['osm_id'] : null,
            'type'         => (string)($props['type'] ?? ($props['osm_value'] ?? '')),
            'lat'          => $lat,
            'lon'          => $lon,
            'address'      => [
                'suburb'       => $props['district']    ?? null,
                'road'         => $props['street']      ?? null,
                'house_number' => $props['housenumber'] ?? null,
                'postcode'     => $props['postcode']    ?? null,
                'city'         => $props['city']        ?? null,
                'town'         => $props['town']        ?? null,
                'village'      => $props['locality']    ?? null,
                'county'       => $props['county']      ?? null,
                'state'        => $props['state']       ?? null,
                'country'      => $props['country']     ?? null,
                'country_code' => $props['countrycode'] ?? null,
            ],
            'source'       => 'photon',
        ];
    }
    return $out;
}

/**
 * #1507 — the full resolved hierarchy for a Photon candidate ("Belfast, Belfast City, Northern Ireland,
 * United Kingdom"), so the echoed pick confirms WHICH place was chosen. city/town/village/locality are
 * alternates for one slot; the first non-empty wins.
 * @link https://photon.komoot.io/
 */
function placesPhotonDisplayName(array $props): string
{
    $locality = $props['city'] ?? $props['town'] ?? $props['village'] ?? $props['locality'] ?? null;
    $parts = array_filter([
        $props['name'] ?? null, $locality, $props['district'] ?? null,
        $props['county'] ?? null, $props['state'] ?? null, $props['country'] ?? null,
    ], static fn($s) => is_string($s) && $s !== '');
    $deduped = [];
    foreach ($parts as $p) {
        if (!end($deduped) || end($deduped) !== $p) { $deduped[] = $p; }
    }
    return implode(', ', $deduped);
}

/** Nominatim (the "search more thoroughly" job). Same null / [] meaning as placesFetchPhoton(). */
function placesFetchNominatim(string $query, int $limit, string $userAgent): ?array
{
    $body = placesHttpGet(PLACES_NOMINATIM_URL . '?' . http_build_query([
        'q' => $query, 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => $limit, 'accept-language' => 'en',
    ]), $userAgent);
    if ($body === null) { return null; }
    $decoded = json_decode($body, true);
    /* A real answer is a LIST. An error such as {"error": "..."} is an object: that is a failure, not "nothing found". */
    if (!is_array($decoded) || !array_is_list($decoded)) { return null; }
    $out = [];
    foreach ($decoded as $r) {
        if (!is_array($r)) { continue; }
        $displayName = trim((string)($r['display_name'] ?? ''));
        if ($displayName === '') { continue; }
        $address = is_array($r['address'] ?? null) ? $r['address'] : [];
        $name = (string)($r['name'] ?? ($address['city'] ?? ($address['town'] ?? ($address['village'] ?? ($address['hamlet'] ?? '')))));
        $out[] = [
            'display_name' => $displayName,
            'name'         => $name !== '' ? $name : null,
            'osm_type'     => (string)($r['osm_type'] ?? ''),
            'osm_id'       => isset($r['osm_id']) ? (int)$r['osm_id'] : null,
            'type'         => (string)($r['type'] ?? ($r['category'] ?? '')),
            'lat'          => isset($r['lat']) ? (float)$r['lat'] : null,
            'lon'          => isset($r['lon']) ? (float)$r['lon'] : null,
            'address'      => $address + ['country_code' => $address['country_code'] ?? null],
            'source'       => 'nominatim',
        ];
    }
    return $out;
}

/**
 * ELI5: wait for our turn, make the one Nominatim call, then keep the turn until a full second has passed
 * since the call began. The turn is a named lock on the shared database, so it is shared by every site.
 * Returns the call's answer, or null if the turn could not be had in time (never calls unthrottled).
 *
 * @param callable():(?array) $call the one outside call
 */
function placesNominatimGate(\mysqli $db, callable $call, int $waitS = PLACES_NOMINATIM_WAIT_S): ?array
{
    $got = false;
    try {
        $st = $db->prepare('SELECT GET_LOCK(?, ?)');
        $name = PLACES_NOMINATIM_LOCK; $wait = max(0, $waitS);
        $st->bind_param('si', $name, $wait);
        $st->execute();
        $got = (int)($st->get_result()->fetch_row()[0] ?? 0) === 1;
        $st->close();
    } catch (\Throwable $e) {
        error_log('[places_client/gate] ' . $e->getMessage());
        return null;
    }
    if (!$got) { return null; }
    $start = microtime(true);
    try {
        return $call();
    } finally {
        $rest = (int)(PLACES_NOMINATIM_GAP_US - (microtime(true) - $start) * 1000000);
        if ($rest > 0) { usleep($rest); }
        try {
            $st = $db->prepare('SELECT RELEASE_LOCK(?)');
            $name = PLACES_NOMINATIM_LOCK;
            $st->bind_param('s', $name);
            $st->execute();
            $st->get_result()?->free();
            $st->close();
        } catch (\Throwable $e) { /* the lock goes when the connection closes */ }
    }
}

/** ELI5: one thorough search at a time per person. True = you hold the person's turn (call placesFindLockRelease() after). */
function placesFindLockAcquire(\mysqli $db, int $userId): bool
{
    $name = 'ihymns_find_u' . $userId;
    $st = $db->prepare('SELECT GET_LOCK(?, 0)');
    $st->bind_param('s', $name);
    $st->execute();
    $got = (int)($st->get_result()->fetch_row()[0] ?? 0) === 1;
    $st->close();
    return $got;
}

function placesFindLockRelease(\mysqli $db, int $userId): void
{
    $name = 'ihymns_find_u' . $userId;
    try {
        $st = $db->prepare('SELECT RELEASE_LOCK(?)');
        $st->bind_param('s', $name);
        $st->execute();
        $st->get_result()?->free();
        $st->close();
    } catch (\Throwable $e) { /* released when the connection closes */ }
}

/** The little marker file that says "Nominatim told us to slow down" (kept in the existing cache folder). */
function placesNominatimBackoffFile(string $cacheDir): string
{
    return $cacheDir . DIRECTORY_SEPARATOR . 'nominatim-backoff.flag';
}

/** The "slow down" marker is kept in the cache folder, or (if that cannot be written) in APCu. */
function placesNominatimBackedOff(string $cacheDir): bool
{
    $f = placesNominatimBackoffFile($cacheDir);
    clearstatcache(true, $f);   /* PHP caches file facts for the whole request: a marker written a moment ago must be seen */
    if (is_file($f) && (int)filemtime($f) + PLACES_NOMINATIM_BACKOFF_S > time()) { return true; }
    return placesApcuAvailable() && apcu_exists('ihymns_nominatim_backoff');
}

/** Can a back-off be remembered at all? If not, a thorough search is refused rather than risk hammering Nominatim. */
function placesNominatimCanRememberBackoff(string $cacheDir): bool
{
    if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0775, true); }
    return (is_dir($cacheDir) && is_writable($cacheDir)) || placesApcuAvailable();
}

function placesNominatimStartBackoff(string $cacheDir): void
{
    if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0775, true); }
    if (is_dir($cacheDir) && @touch(placesNominatimBackoffFile($cacheDir))) { return; }
    if (placesApcuAvailable()) { apcu_store('ihymns_nominatim_backoff', time(), PLACES_NOMINATIM_BACKOFF_S); }
}

/** The one Nominatim call: refuses while backed off, and starts a back-off if Nominatim says 403 or 429. */
function placesNominatimCall(string $query, int $limit, string $userAgent, string $cacheDir): ?array
{
    if (placesNominatimBackedOff($cacheDir)) { return null; }
    if (!placesNominatimCanRememberBackoff($cacheDir)) {
        error_log('[places_client] no writable cache folder and no APCu: refusing the thorough search (a back-off could not be remembered)');
        return null;
    }
    $r = placesFetchNominatim($query, $limit, $userAgent);
    if ($r === null) {
        $status = (int)($GLOBALS['IHYMNS_PLACES_LAST_STATUS'] ?? 0);
        if ($status === 403 || $status === 429) { placesNominatimStartBackoff($cacheDir); }
    }
    return $r;
}

/**
 * Search. Modes: 'suggest' (typing: Photon ONLY) or 'find' (pressed "Search more thoroughly": Nominatim).
 *
 * @param array{db?:\mysqli,lockWait?:int} $opts  'db' lets a test supply the connection used for the Nominatim turn; 'lockWait' the seconds to wait for it.
 * @return array{results:array,ok:bool}  ok=false means the service did not answer (nothing was cached).
 */
function placesSearch(string $query, int $limit, string $cacheDir, string $userAgent, string $mode = 'suggest', array $opts = []): array
{
    $mode     = $mode === 'find' ? 'find' : 'suggest';
    $cacheKey = hash('sha256', strtolower($query) . '|' . $limit . '|' . $mode);
    $apcuKey  = 'ihymns_place_search_' . $cacheKey;
    if (placesApcuAvailable()) {
        $hit = apcu_fetch($apcuKey, $okHit);
        if ($okHit && is_array($hit)) { return ['results' => $hit, 'ok' => true]; }
    }
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . substr($cacheKey, 0, 2) . DIRECTORY_SEPARATOR . $cacheKey . '.json';
    $cached = placesCacheRead($cacheFile);
    if ($cached !== null) {
        if (placesApcuAvailable()) { apcu_store($apcuKey, $cached, PLACES_MEMORY_TTL); }
        return ['results' => $cached, 'ok' => true];
    }

    if ($mode === 'find') {
        $db = $opts['db'] ?? null;
        if (!$db instanceof \mysqli) {
            try { $db = getDbMysqli(); } catch (\Throwable $e) { $db = null; }
        }
        /* Backed off already? Say so BEFORE queueing for the one-a-second turn, so a refused request holds no turn. */
        if (placesNominatimBackedOff($cacheDir)) { return ['results' => [], 'ok' => false]; }
        /* Same for "could a back-off even be remembered?": checked here, beside the other early refusal, so a refused
           search never holds the shared turn (the same check inside placesNominatimCall stays as a second line). */
        if (!placesNominatimCanRememberBackoff($cacheDir)) {
            error_log('[places_client] no writable cache folder and no APCu: refusing the thorough search (a back-off could not be remembered)');
            return ['results' => [], 'ok' => false];
        }
        $results = $db instanceof \mysqli
            ? placesNominatimGate($db, static fn() => placesNominatimCall($query, $limit, $userAgent, $cacheDir), (int)($opts['lockWait'] ?? PLACES_NOMINATIM_WAIT_S))
            : null;
    } else {
        $results = placesFetchPhoton($query, $limit, $userAgent);
    }
    if ($results === null) {
        return ['results' => [], 'ok' => false];   /* a failure is NEVER remembered as "no results" */
    }
    placesCacheWrite($cacheFile, $results);
    if (placesApcuAvailable()) { apcu_store($apcuKey, $results, PLACES_MEMORY_TTL); }
    return ['results' => $results, 'ok' => true];
}

function placesApcuAvailable(): bool
{
    static $available = null;
    if ($available === null) {
        $available = extension_loaded('apcu') && function_exists('apcu_fetch') && function_exists('apcu_store')
            && (bool)ini_get('apc.enabled') && (PHP_SAPI !== 'cli' || (bool)ini_get('apc.enable_cli'));
    }
    return $available;
}

/** A real answer with results lasts 7 days; an honest "nothing found" only 1 hour. */
function placesCacheRead(string $file): ?array
{
    if (!is_file($file)) { return null; }
    $raw = @file_get_contents($file);
    if ($raw === false) { return null; }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) { return null; }
    $ttl = $decoded === [] ? PLACES_EMPTY_TTL : PLACES_SEARCH_TTL;
    if ((int)filemtime($file) + $ttl < time()) { return null; }
    return $decoded;
}

function placesCacheWrite(string $file, array $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return; }
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));   /* atomic: tmp + rename */
    if (@file_put_contents($tmp, json_encode($data)) === false) { return; }
    @rename($tmp, $file);
}
