<?php

declare(strict_types=1);

/* First: record this request (#2497). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php';
requestLogStart('manage');

/**
 * iHymns — Places API (live geocoder proxy + tblPlaces upsert)
 *
 * Routes the admin's location-autocomplete UX through a single
 * backend so we control:
 *   - The User-Agent (Nominatim ToS requires a contact-bearing UA — always
     the generic iHymns contact, NEVER a signed-in person's own email)
 *   - Response caching: an APCu in-memory tier (short TTL, #1507 —
 *     see placesSearch()) IN FRONT OF the existing file cache under
 *     data_share/place_cache (long TTL, unchanged)
 *   - Rate limiting (per signed-in person: 30 searches a minute, and
 *     5 a minute for the slower "find" search)
 *   - Two jobs, never a fallback: typing asks Photon only; the
 *     "Search more thoroughly" button asks Nominatim, one call a second
 *     across all sites (see includes/places_client.php)
 *   - The upsert into tblPlaces (so two curators picking "Sydney"
 *     resolve to the same row)
 *
 * Actions:
 *   GET  ?action=search&q=<query>[&limit=8][&mode=suggest|find]
 *       Live autocomplete (suggest = Photon; find = Nominatim, on request only). Returns [{display_name, name, address,
 *       osm_type, osm_id, lat, lon, type}, …].
 *   POST ?action=upsert  (JSON body = chosen candidate)
 *       Persist a picked candidate into tblPlaces. Returns the
 *       freshly-loaded row (with its database Id).
 *
 * `?action=get&id=<int>` — documented here through remediation X3
 * (2026-07-30) as "used by edit forms that want to re-render a chip from a
 * stored FK" — was removed: no edit form ever called it (orphan inventory
 * §2.9). A curator PHP page that needs a place by id calls
 * `placesLoadById(mysqli, int)` from includes/places.php directly
 * (manage/venues.php does exactly this) — no HTTP round trip needed for a
 * same-process read.
 *
 * Auth: writes (upsert) need editor+. The address SEARCH is also open to a
 * church admin / owner of at least one church (#2423), so they can fill in
 * their own church's venue; nothing else is. Curators and church admins are
 * the only audience — a
 * /manage/ session cookie (or the cross-subdomain `ihymns_auth` cookie
 * adopted into one) OR an `Authorization: Bearer <token>` header resolved
 * via the same `tblApiTokens` path api.php uses (`.claude/
 * api-coverage-2026-08-28.md` §3 X3 — a native venue/place picker has no
 * cookie jar).
 */

/* A require/parse FATAL before the try/catch further down surfaces as a BARE HTTP 500
   with NO body — invisible to the admin client's `detail` renderer (this file has now
   had two such load-time path fatals: #1180 and #1365). This shutdown hook converts any
   uncaught fatal into a diagnostic JSON 500 so the next one is visible immediately. */
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true)) {
        return;   /* normal shutdown — nothing to report */
    }
    $where = basename((string)($e['file'] ?? '')) . ':' . (int)($e['line'] ?? 0);
    $GLOBALS['_ihymnsCrashAnswered'] = true;   /* this handler answers */
    $GLOBALS['_ihymnsFatalError'] = $e;        /* for the activity log's handler */
    $rid = function_exists('activityLogRequestId') ? activityLogRequestId() : bin2hex(random_bytes(8));
    error_log('[places-api rid=' . $rid . '] FATAL ' . ($e['message'] ?? '') . ' @ ' . $where);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
    }
    /* Path/message only when explicitly debugging — a load fatal can fire before the
       auth gate, so never leak server paths to an unauthenticated caller by default. */
    echo json_encode([
        'error'  => 'Internal error (load).',
        'request_id' => $rid,
    ]);
});

/* Admin auth + CSRF helpers (isAuthenticated / getCurrentUser / hasRole /
   validateCsrfRequest) live in manage/includes/auth.php — i.e. THIS file's OWN
   directory (__DIR__/includes/), NOT the public includes/ one level up. The original
   #996 require used dirname(__DIR__)/includes/auth.php = <webroot>/includes/auth.php,
   which DOES NOT EXIST (auth.php is manage-only), so EVERY request fatal-ed at load and
   the place typeahead never worked (#1365). db_mysql.php / places.php below DO live in
   the public includes/ and so correctly keep dirname(__DIR__). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
/* apiTokenResolveBearerUser() — the shared Authorization: Bearer verification
   core (includes/api_tokens.php; `.claude/api-coverage-2026-08-28.md` §3 X3
   — a native venue/place picker has no /manage/ session cookie), the SAME
   function manage/editor/api2.php's seam
   delegates to (rule #22 — one verification core, not a third copy
   forked here). auth.php (required above) already pulls in db_mysql.php, so
   getDbMysqli() below needs no extra require. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api_tokens.php';

header('Content-Type: application/json; charset=UTF-8');

/* BEARER-THEN-COOKIE (`.claude/api-coverage-2026-08-28.md` §3 X3): a Bearer
 * token is tried FIRST and entirely independently of the cookie/session path
 * below — on a miss (no header, malformed, expired, unknown, inactive user)
 * apiTokenResolveBearerUser() returns null and control falls through to
 * EXACTLY the pre-existing isAuthenticated()/getCurrentUser() cookie check,
 * unchanged in every particular, so an existing web-admin request that
 * carries no Authorization header runs through the SAME code path it always
 * did. $placesBearerAuthed is read by the CSRF gate on the upsert action
 * further down (mirrors the api2.php / legacy api.php exemption). */
$placesBearerUser    = apiTokenResolveBearerUser(getDbMysqli());
$placesBearerAuthed  = ($placesBearerUser !== null);
if ($placesBearerAuthed) {
    $currentUser = $placesBearerUser;
} else {
    if (!isAuthenticated()) {
        http_response_code(401);
        echo json_encode(['error' => 'Authentication required.']);
        exit;
    }
    $currentUser = getCurrentUser();
}
/* #2423 item 5: a church admin / owner (userIsOrgAdminOf non-empty) may use the address SEARCH, so they can fill in
   their own church's venue. Anything that WRITES (upsert) stays editor-only exactly as before. The write check is
   decided first, from the request alone, so a church admin can never reach it. */
$placesIsWrite     = (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') || ((string)($_REQUEST['action'] ?? '') !== 'search');
$placesIsEditor    = $currentUser && hasRole($currentUser['role'], 'editor');
$placesIsChurchAdm = false;
if ($currentUser && !$placesIsEditor && !$placesIsWrite) {
    $placesIsChurchAdm = userIsOrgAdminOf((int)($currentUser['id'] ?? $currentUser['Id'] ?? 0)) !== [];
}
if (!$currentUser || (!$placesIsEditor && !$placesIsChurchAdm)) {
    http_response_code(403);
    echo json_encode(['error' => 'Editor access required.']);
    exit;
}

/* These were dirname(__DIR__, 2) . '/public_html/includes/…' — which assumes a
   NESTED public_html and only resolved in the repo (appWeb/public_html/). On the
   deployed server public_html IS the web root, so that path doesn't exist and the
   require_once threw a FATAL at load — BEFORE the try/catch below — surfacing as a
   bare HTTP 500 on every Composition-Origin lookup (#1180). db_mysql.php + places.php
   DO live in the public includes/, so dirname(__DIR__)/includes/… resolves them on
   BOTH layouts (the repo's nested public_html and the deployed web root). NOTE: auth.php
   above is the exception — it is manage-only, so it uses __DIR__/includes/ (#1365). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'places.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'places_client.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'read_rate_limit.php';

/* =========================================================================
 * Configuration
 * ========================================================================= */

const PLACES_MAX_LIMIT     = 12;
const PLACES_DEFAULT_LIMIT = 8;
/* Searches one signed-in person may make a minute (rule: a real limit, not a claim). */
const PLACES_USER_PER_MIN  = 30;
/* The slower "Search more thoroughly" searches one person may make a minute. */
const PLACES_FIND_PER_MIN  = 5;

/* The cache lives under data_share/ — that directory already exists
   and is writable (alongside SQLite, song_data and setlist_json). */
$placesCacheDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data_share' . DIRECTORY_SEPARATOR . 'place_cache';
if (!is_dir($placesCacheDir)) {
    /* Best-effort — if mkdir fails the cache simply doesn't hit. */
    @mkdir($placesCacheDir, 0775, true);
}

/* Build the contact-bearing UA Nominatim's ToS requires. ALWAYS the generic
   iHymns contact: a signed-in person's own email must never be sent to the
   outside address services (privacy, #2423). The $user argument is kept only
   so callers need not change; it is deliberately not read. */
function _placesUserAgent(array $user): string
{
    return 'iHymns/1.0 (+admin@ihymns.app)';
}

/* =========================================================================
 * Dispatch
 * ========================================================================= */

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_REQUEST['action'] ?? '');

try {
    if ($method === 'GET' && $action === 'search') {
        $query = trim((string)($_GET['q'] ?? ''));
        $limit = (int)($_GET['limit'] ?? PLACES_DEFAULT_LIMIT);
        $limit = max(1, min(PLACES_MAX_LIMIT, $limit));
        if ($query === '' || mb_strlen($query) < 2) {
            echo json_encode(['query' => $query, 'results' => []]);
            exit;
        }
        /* Done with the session: a search can take seconds, and a held session lock would stall every other
           request this person makes. Nothing below writes to the session. */
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $placesUid = (int)($currentUser['id'] ?? $currentUser['Id'] ?? 0);
        /* Per-person limit (a 429 and exit when exceeded; fails open if the limiter table is absent). */
        enforceReadRateLimit('places_search', PLACES_USER_PER_MIN, 0, placesLimiterKey($placesUid));
        $mode = placesRequestMode($_GET['mode'] ?? null);
        $findDb = null;
        if ($mode === 'find') {
            /* The slow search: only one at a time per person (so one person cannot tie up the web workers waiting
               for Nominatim's one-a-second turn), and its own small limit. The "already running" check comes FIRST,
               so a refused second click does not use up one of the person's 5 thorough searches a minute. */
            $findDb = getDbMysqli();
            if (!placesFindLockAcquire($findDb, $placesUid)) {
                http_response_code(429);
                echo json_encode(['error' => 'Your earlier thorough search is still finishing. Try again in a few seconds.', 'reason' => 'find_in_progress']);
                exit;
            }
            enforceReadRateLimit('places_find', PLACES_FIND_PER_MIN, 0, placesLimiterKey($placesUid));
        }
        try {
            $found = placesSearch($query, $limit, $placesCacheDir, _placesUserAgent($currentUser), $mode);
        } finally {
            if ($findDb !== null) { placesFindLockRelease($findDb, $placesUid); }
        }
        echo json_encode(placesSearchResponse($query, $mode, $found));
        exit;
    }

    if ($method === 'POST' && $action === 'upsert') {
        /* CSRF (security sweep): this write previously had NO CSRF check. Robust
           same-origin validation (the place-search client sends X-Requested-With); a
           header token is accepted too. Editor auth already enforced above.
           BEARER EXEMPTION (`.claude/api-coverage-2026-08-28.md` §3 X3): a
           Bearer-authenticated POST carries no ambient browser credential at
           all — the Authorization header is an explicit, out-of-band value a
           cross-site page cannot attach to a forged request (unlike a
           cookie, which the browser attaches automatically), so it is
           CSRF-immune BY CONSTRUCTION. validateCsrfRequest() is skipped
           entirely for a Bearer-authed request ($placesBearerAuthed ===
           true, set by the guard above) — it only ever runs for the COOKIE
           path, mirroring the same exemption in api2.php / the legacy
           editor api.php. */
        if (!$placesBearerAuthed && !validateCsrfRequest($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            http_response_code(403);
            echo json_encode(['error' => 'CSRF check failed — please retry.']);
            exit;
        }
        /* JSON body — the client posts back one of the candidates
           returned by ?action=search. We re-normalise + upsert. */
        $bodyRaw = (string)file_get_contents('php://input');
        $body    = json_decode($bodyRaw, true);
        if (!is_array($body)) {
            http_response_code(400);
            echo json_encode(['error' => 'JSON body required.']);
            exit;
        }
        $db = getDbMysqli();
        if (!$db) {
            http_response_code(500);
            echo json_encode(['error' => 'Database connection failed.']);
            exit;
        }
        $row = placesUpsertFromPayload($db, $body);
        if ($row === null) {
            http_response_code(503);
            echo json_encode([
                'error' => 'tblPlaces not available — run the Places Registry migration first.',
            ]);
            exit;
        }
        echo json_encode(['place' => $row]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action.']);
    exit;
} catch (\Throwable $e) {
    /* Always log server-side so a recurring geocoder/host failure leaves a
       trail even when no admin is watching (#1180 debugging aid). */
    error_log('[places-api] ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500);
    /* Surface the detail to admins (or IHYMNS_DEBUG) so the curator sees WHY
       the lookup failed instead of a bare 500 — the place-search dropdown
       renders this `detail` inline. */
    $isAdmin = isset($currentUser['role']) && hasRole($currentUser['role'], 'admin');
    echo json_encode([
        'error'  => 'Internal error.',
        'detail' => ((defined('IHYMNS_DEBUG') && IHYMNS_DEBUG) || $isAdmin)
            ? ($e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine())
            : null,
    ]);
    exit;
}
