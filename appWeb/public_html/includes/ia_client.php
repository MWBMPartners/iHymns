<?php

declare(strict_types=1);

/**
 * iHymns — Internet Archive (archive.org) read client (#1766)
 *
 * ELI5: this file asks the Internet Archive's public website for two things —
 * "what do you know about this scanned book?" (metadata) and "what did your
 * OCR software read off its pages?" (the full-text file) — and hands back
 * plain data. It never changes anything on archive.org (GET requests only)
 * and it never guesses at a server to talk to: every URL it dials is checked
 * first against an allow-list so a hostile or corrupted answer from
 * archive.org can never redirect this server somewhere else (SSRF).
 *
 * DETAIL:
 * -------
 * Modelled line-for-line on the two existing outbound-service clients
 * (`includes/intapps_client.php`, `includes/cuercode_client.php` — rule #22):
 * `declare(strict_types=1)`, side-effect-free to require (functions +
 * constants only — requiring this file opens no DB connection and makes no
 * HTTP call), returns null/typed-array on ANY failure, NEVER throws into a
 * page render. Unlike those two clients this one needs no API key —
 * archive.org's metadata + full-text reads are public/anonymous — so there
 * is no `*Enabled()` dormancy gate; the gate here is purely "did the request
 * succeed", answered by a null return.
 *
 * archive.org read endpoints:
 *
 *   Metadata:  GET https://archive.org/metadata/<identifier>
 *              -> JSON: { "metadata": {title, language, ...},
 *                         "files": [ {name, format, size, sha1|md5, ...}, ... ],
 *                         "server": "ia601409.us.archive.org",
 *                         "d1": "...", "d2": "...",       <- fallback datanodes
 *                         "dir": "/12/items/<identifier>" }
 *              A NONEXISTENT identifier answers HTTP 200 with body "{}" —
 *              treated as null (no 'files' array present).
 *
 *   Full text: the derived plain-text OCR file, normally named
 *              "<identifier>_djvu.txt" (a files[] entry with format
 *              "DjVuTXT"). The friendly URL
 *              https://archive.org/download/<identifier>/<identifier>_djvu.txt
 *              answers HTTP 302 to a datanode — and this client NEVER
 *              follows redirects (house SSRF rule). So it builds the DIRECT
 *              datanode URL from the metadata response instead:
 *                  https://{server}{dir}/{fileName}
 *              validating {server} against the ".archive.org" host-suffix
 *              allowlist BEFORE dialling — a hostile/tampered metadata body
 *              must not be able to steer this server at an arbitrary host
 *              (SSRF *via* the metadata response, not just the config).
 *              d1/d2 are legitimate fallback datanode hosts, same
 *              validation.
 *
 *   (Alternative NOT used in Phase 1: the BookReader search-inside API —
 *   per-page hit coordinates, but paginated + rate-limited; noted here for
 *   Phase 2's page-anchoring, never built in this file.)
 *
 * SANDBOX CONSTRAINT: no live archive.org fetch is possible in the build/CI
 * sandbox (no network). Everything here is proven against the PURE URL
 * resolvers (`_iaResolveUrl()` / `_iaDatanodeUrl()`, unit-tested with a full
 * truth table in `tests/php/test-ia-reconcile-guards.php`) plus the
 * fixture-injection seam described on `iaFetchFulltext()` below — never a
 * real fetch.
 *
 * OPEN BOOKS ONLY (#1766, D-034, D-166): a book the Archive only lends, or
 * has locked, is refused by `iaAccessRefusal()` before its text is asked for
 * or read from our saved copy. There is deliberately no way round it: no
 * setting, no admin override, no sign-in to the Archive.
 *
 * @see .claude/ia-ocr-94-plan.md §1  (the full design this file implements)
 * @link https://archive.org/developers/metadata-schema/  archive.org metadata API docs
 * @link https://www.php.net/manual/en/book.curl.php
 * @see includes/intapps_client.php  the outbound-service precedent this mirrors (rule #22)
 * @see includes/cuercode_client.php the second outbound-service precedent
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'request_log_start.php';   /* activityLogOutbound() (#2497) */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php'; /* getAppSetting() */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'network_guard.php'; /* L-2 security-audit follow-up — ihymnsHostResolvesPrivate() */

/* -------------------------------------------------------------------------
 * SETTINGS KEYS + CONSTANTS — defined ONCE here so no other file re-types a
 * literal and drifts (rule #35).
 * ---------------------------------------------------------------------- */
const IA_SETTING_BASE_URL       = 'ia_base_url';        /* default https://archive.org */
/* '1' only on a local/test install so the fixture-injection stub is
   reachable over http:// — the intapps/cuercode loopback carve-out,
   verbatim (see _iaResolveUrl()). */
const IA_SETTING_ALLOW_LOOPBACK = 'ia_allow_loopback';

const IA_DEFAULT_BASE_URL = 'https://archive.org';
/* Datanode host allowlist: a resolved datanode host must END WITH this
   suffix (case-insensitive, checked in _iaDatanodeUrl()). */
const IA_DATANODE_SUFFIX  = '.archive.org';

const IA_USER_AGENT = 'iHymns-Reconcile/1.0 (+https://ihymns.app)';

/* Timeouts — a DOCUMENTED deviation from the 2s/3s house band
   (ip_geolocation/intapps/cuercode): those bound PUBLIC hot paths. This
   client is reachable ONLY from an admin-triggered, entitlement-gated POST
   (tests/php/test-ia-reconcile-guards.php's "not-public" assertion proves
   this tree-derived, not just claimed), and a hymnal `_djvu.txt` is
   megabytes — a 2-3s timeout would fail every real fetch. */
const IA_CURL_CONNECT_TIMEOUT  = 5;
const IA_CURL_TIMEOUT_METADATA = 15;
const IA_CURL_TIMEOUT_FULLTEXT = 60;

/* 2 MiB — files[] can be long on multi-file items. */
const IA_MAX_METADATA_BYTES = 2097152;
/* 15 MiB — deliberately UNDER MEDIUMTEXT's 16,777,215-byte cap so a cached
   payload can never overflow tblIaFetchCache.Payload. */
const IA_MAX_FULLTEXT_BYTES = 15728640;
/* The word-position file is far bigger than the text: 13 MB and 19 MB for the two books on #1766. */
const IA_MAX_WORDBOX_BYTES = 41943040;

/* Collections that refuse a book: lending copies, "view online only", and items
   limited by place or sign-in. Any one is enough (the safe reading: an open
   copy elsewhere can always be used). */
const IA_REFUSED_COLLECTIONS = ['inlibrary', 'printdisabled', 'lendinglibrary', 'stream_only', 'geo_restricted', 'loggedin'];

/* Marks that refuse a book when set, on the item or in its metadata. */
const IA_REFUSED_MARKS = ['is_dark', 'nodownload', 'access-restricted-item', 'stream_only', 'geo_restricted', 'loggedin'];

/* "Slow down" answers (HTTP 429 or 503). The time we may ask again is kept in
   tblAppSettings so the next page load waits too. */
const IA_SETTING_SLOW_DOWN_UNTIL   = 'ia_slow_down_until';
const IA_SLOW_DOWN_DEFAULT_SECONDS = 300;   /* when the Archive names no time */
const IA_SLOW_DOWN_MAX_SECONDS     = 86400;

const IA_METADATA_TTL_SECONDS = 86400;    /* 24 h */
const IA_FULLTEXT_TTL_SECONDS = 2592000;  /* 30 days — a finished scan's OCR is effectively immutable */

/* One part of a big file. The Archive's speed varies from 2 to 55 seconds for the
   same size of file, so the book import fetches it piece by piece (#1766). */
const IA_PART_BYTES   = 2097152;
const IA_PART_TIMEOUT = 25;
/* Compare a scan reads the word-position file in parts too (#2546), of the size above, with
   one limit for the whole file. A file of 5 MiB or less is still one request: 60 seconds for
   it asks less speed than 25 seconds for one part. Any bigger file needed more speed in one
   request than a part needs, so at a steady speed the parts are not the tighter limit. This
   leaves out the start-up delay each part pays, so very near the old limit a file can still be lost. */
const IA_WORDBOX_PART_BYTES    = IA_PART_BYTES;
const IA_WORDBOX_PARTS_OVER    = 5 * 1048576;
const IA_WORDBOX_TOTAL_SECONDS = 120;
/** One page picture (#1766 step 5). */
const IA_PICTURE_TIMEOUT = 30;
const IA_MAX_PICTURE_BYTES = 12582912;

/* Book search (#1766): fields asked for, and how many rows a page holds. */
const IA_SEARCH_ROWS      = 20;
const IA_SEARCH_FIELDS    = ['identifier', 'title', 'creator', 'publisher', 'date', 'collection', 'imagecount'];
const IA_MAX_SEARCH_BYTES = 1048576;
/* A search result in one of these is most likely lent, not downloadable. A hint only:
   the book's own live details decide (iaAccessRefusal()). */
const IA_LENDING_HINT_COLLECTIONS = ['inlibrary', 'printdisabled', 'internetarchivebooks'];

/* Design-for-later, NOT built in Phase 1 (no consumer, no schema impact):
   if authorized fetches are ever needed, add `ia_s3_access_key` +
   `ia_s3_secret_key` settings, register `ia_s3_secret_key` in
   secretSettingKeys() (includes/secret_crypto.php — the
   `apple_apns_private_key` comment there is the precedent for registering a
   not-yet-used key), and send `Authorization: LOW <access>:<secret>`. */

/**
 * ELI5: does this look like a real archive.org item identifier?
 * WHY: archive.org's own identifier rule (1-100 chars, [A-Za-z0-9._-],
 * starts alphanumeric) — the FIRST gate before any URL is even built, so a
 * garbage/hostile identifier never reaches path construction.
 *
 * DUPLICATED (deliberately, as a literal) in
 * `ihymns_canonical_ia_identifier()` (includes/identifier_normalize.php) —
 * that module is dependency-free by design (rule #22's "one fold" instinct
 * applied to identifier shape, not the fold logic itself). The two literals
 * are mechanically held in sync by
 * `tests/php/test-ia-reconcile-guards.php` (rule #35).
 */
function iaIdentifierValid(string $identifier): bool
{
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $identifier);
}

/**
 * ELI5: is the "test on a local machine only" http:// exception switched on?
 */
function _iaAllowLoopback(): bool
{
    return (string)(getAppSetting(IA_SETTING_ALLOW_LOOPBACK, '0') ?? '0') === '1';
}

/**
 * ELI5: which base URL should we be talking to? (real archive.org, or a
 * local test stub).
 */
function _iaBaseUrl(): string
{
    $base = trim((string)(getAppSetting(IA_SETTING_BASE_URL, IA_DEFAULT_BASE_URL) ?? ''));
    return $base !== '' ? $base : IA_DEFAULT_BASE_URL;
}

/**
 * ELI5: is this a URL we're actually allowed to dial?
 * WHY: PURE SSRF gate — IDENTICAL shape to `_cuercodeResolveUrl()` /
 * `_intappsResolveUrl()` (rule #22 — one pattern, not a fresh one per
 * client): `https://` is always allowed; `http://` is allowed ONLY when the
 * loopback knob is on AND the host is literally `127.0.0.1` / `::1` /
 * `localhost` (the fixture-injection seam is the one legitimate reason this
 * carve-out exists — it can never reach a real host on the public
 * internet). The returned URL is rebuilt from ONLY the parsed
 * scheme/host/port + the caller's fixed `$path` — never the raw `$baseUrl`
 * string re-concatenated with anything — so the request stays host-bound to
 * the CONFIGURED host on the CONFIGURED scheme.
 *
 * @return array{0:string,1:string}|null [$fullUrl, $host] or null if refused.
 */
function _iaResolveUrl(string $baseUrl, string $path, bool $allowLoopback): ?array
{
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower((string)$parts['scheme']);
    $host   = strtolower((string)$parts['host']);
    /* F-1 (2026-08-30 correctness review): parse_url() returns an IPv6
       literal host WITH its brackets (`[::1]`), but both checks below
       compare/classify the BARE address — without this, a bracketed
       loopback or private literal (`[::1]`, `[fd00:ec2::254]`) matched
       neither the carve-out below NOR the SSRF guard and slipped through
       as "not private". $host itself stays bracket-intact (it's what
       builds the dialled URL for curl below); only this classification
       copy is normalised. */
    $hostForCheck = ihymnsNormalizeHostLiteral($host);
    $isLoopbackHost = in_array($hostForCheck, ['127.0.0.1', '::1', 'localhost'], true);

    if ($scheme === 'https') {
        /* always allowed */
    } elseif ($scheme === 'http' && $allowLoopback && $isLoopbackHost) {
        /* the local/test-only carve-out */
    } else {
        return null;
    }

    /* L-2 (2026-08-30 security-audit follow-up) — destination-restriction
       check, identical in shape to _cuercodeResolveUrl()/_intappsResolveUrl():
       refuse a private/reserved resolved host (including the
       169.254.169.254 cloud-metadata address) so a mistaken or hostile
       ia_base_url can't turn this outbound client into an SSRF probe of the
       internal network. Skipped ONLY by the same ia_allow_loopback knob that
       already unlocks the http+loopback local-test carve-out above. Shared
       core: ihymnsHostResolvesPrivate() in includes/network_guard.php. */
    if (!$allowLoopback && ihymnsHostResolvesPrivate($hostForCheck)) {
        return null;
    }

    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    return [$scheme . '://' . $host . $port . $path, $host];
}

/**
 * ELI5: one URL path segment, made safe to drop into a URL.
 * WHY: shared by `_iaDatanodeUrl()`'s $dir/$fileName sanitisation — rejects
 * `.` / `..` / empty segments (path traversal) and percent-encodes
 * everything else.
 */
function _iaSanitizePathSegment(string $segment): ?string
{
    if ($segment === '' || $segment === '.' || $segment === '..') {
        return null;
    }
    return rawurlencode($segment);
}

/**
 * ELI5: clean up a whole path (like "/12/items/foo") into something safe to
 * paste into a URL — no `..` allowed anywhere in it.
 *
 * @return string|null Leading-slash path (e.g. "/12/items/foo"), or null
 *                      when the path is empty or contains a refused segment.
 */
function _iaSanitizePath(string $path): ?string
{
    $path = str_replace('\\', '/', $path);
    $clean = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '') {
            continue; /* collapses leading/trailing/repeated slashes */
        }
        $enc = _iaSanitizePathSegment($segment);
        if ($enc === null) {
            return null;
        }
        $clean[] = $enc;
    }
    if (!$clean) {
        return null;
    }
    return '/' . implode('/', $clean);
}

/**
 * ELI5: is this a real archive.org "datanode" (the machine that actually
 * holds the file bytes), and is the file path safe?
 * WHY: the SECOND SSRF gate — for a host that arrives in DATA (the metadata
 * response's `server`/`d1`/`d2` fields), not config. `$server` must
 * (lowercased, no scheme, no port, no slash, no `@`, no `..`) end with
 * `IA_DATANODE_SUFFIX`; `$dir` and `$fileName` are path-sanitised via
 * `_iaSanitizePath()` / `_iaSanitizePathSegment()` — leading-slash
 * normalised, percent-encoded per segment, `..` segments refused. Always
 * `https://` — datanodes are never the loopback stub (see
 * `iaFetchFulltext()`'s stub branch, which never calls this function).
 *
 * @return string|null the full https:// URL, or null if refused.
 */
function _iaDatanodeUrl(string $server, string $dir, string $fileName): ?string
{
    $server = strtolower(trim($server));
    if ($server === ''
        || !preg_match('/^[a-z0-9.-]+$/', $server)
        || str_contains($server, '..')
        || !str_ends_with($server, IA_DATANODE_SUFFIX)
    ) {
        return null;
    }

    $dirPath = _iaSanitizePath($dir);
    if ($dirPath === null) {
        return null;
    }

    /* fileName must be a single path segment — a slash inside it would be a
       second, unaccounted-for path element smuggled past the dir check. */
    if (str_contains($fileName, '/')) {
        return null;
    }
    $fileSeg = _iaSanitizePathSegment($fileName);
    if ($fileSeg === null) {
        return null;
    }

    return 'https://' . $server . $dirPath . '/' . $fileSeg;
}

/**
 * ELI5: strip a UTF-8 byte-order-mark and any stray non-UTF-8 / control
 * bytes out of a fetched text blob.
 * WHY: mysqli STRICT + utf8mb4 THROWS on the first malformed byte at
 * cache-INSERT time (plan .claude/ia-ocr-94-plan.md §8-G) — this step is load-bearing, not
 * cosmetic. Keeps `\n` `\t` `\f` (the segmenter's own structural markers);
 * strips every other C0 control byte + DEL.
 */
function _iaSanitizeText(string $raw): string
{
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    mb_substitute_character(0xFFFD);
    $clean = @mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    if (!is_string($clean)) {
        $clean = $raw;
    }
    /* Strip control chars except \t (0x09) \n (0x0A) \f (0x0C). */
    return (string)preg_replace('/[\x00-\x08\x0B\x0D\x0E-\x1F\x7F]/', '', $clean);
}

/**
 * ELI5: does the Archive's "yes/no" mark say yes?
 * WHY: the metadata writes it as "true", true or "1". Anything that is not a
 * clear "no" counts as yes, so an unfamiliar value locks the book.
 */
function _iaFlagSet(mixed $value): bool
{
    if (is_string($value)) {
        $value = strtolower(trim($value));
    }
    return !in_array($value, [null, false, 0, '', '0', 'false'], true);
}

/**
 * ELI5: the list of collections a book is in, or null if we cannot read it.
 * WHY: the Archive writes one name, a list of names, or names joined with ";".
 * Anything else, or no name at all, means we cannot tell it is open.
 *
 * @return list<string>|null lower-case, trimmed names
 */
function _iaCollections(mixed $value): ?array
{
    if (is_string($value)) {
        $value = [$value];
    }
    if (!is_array($value) || !array_is_list($value)) {
        return null;
    }
    $names = [];
    foreach ($value as $entry) {
        if (!is_string($entry)) {
            return null;
        }
        foreach (explode(';', $entry) as $name) {
            $name = strtolower(trim($name));
            if ($name !== '') {
                $names[] = $name;
            }
        }
    }
    return $names === [] ? null : $names;
}

/**
 * ELI5: may this book's words be taken? Null means yes; otherwise the sentence
 * to show the curator.
 * WHY (#1766, D-166): only openly downloadable items may be fetched. Refused:
 * a lending, "view online only", place- or sign-in-limited item, an item taken
 * down or with downloads off, any plain-text file marked private, and metadata
 * too thin or oddly shaped to tell (no metadata, or no readable collection).
 *
 * @param array<mixed> $metadata archive.org /metadata/<identifier> answer
 * @return string|null plain text (NOT HTML — escape before printing)
 * @link https://help.archive.org/help/borrowing-from-the-lending-library/
 */
function iaAccessRefusal(array $metadata): ?string
{
    $about       = is_array($metadata['metadata'] ?? null) ? $metadata['metadata'] : [];
    $collections = _iaCollections($about['collection'] ?? null);
    $locked      = $collections === null || array_intersect($collections, IA_REFUSED_COLLECTIONS) !== [];

    foreach (IA_REFUSED_MARKS as $mark) {
        $locked = $locked || _iaFlagSet($metadata[$mark] ?? null) || _iaFlagSet($about[$mark] ?? null);
    }
    foreach ((array)($metadata['files'] ?? []) as $file) {
        if (!is_array($file) || !_iaFlagSet($file['private'] ?? null)) {
            continue;
        }
        if (($file['format'] ?? '') === 'DjVuTXT' || str_ends_with((string)($file['name'] ?? ''), '_djvu.txt')
            || str_ends_with((string)($file['name'] ?? ''), '_djvu.xml')) {
            $locked = true;
        }
    }
    if (!$locked) {
        return null;
    }

    /* Public details only, so the curator knows which book was refused. */
    $title = is_string($about['title'] ?? null) ? trim($about['title']) : '';
    $date  = is_string($about['date'] ?? null) ? trim($about['date']) : '';
    $book  = $title === '' ? 'This book' : '"' . $title . '"' . ($date === '' ? '' : ' (' . $date . ')');

    return $book . ' can only be borrowed, or is locked, on the Internet Archive, so its words '
        . 'cannot be imported. Look for an openly downloadable copy of the same book, or use '
        . 'your own scan or a file the rights holder gave you.';
}

/**
 * ELI5: how long did the Archive ask us to wait?
 * WHY: Retry-After is either a number of seconds or a date.
 * @link https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Retry-After
 */
function _iaRetryAfterSeconds(?string $header, int $now): int
{
    $header  = trim((string)$header);
    $seconds = 0;
    if (ctype_digit($header)) {
        $seconds = (int)$header;
    } elseif (str_contains($header, ',')) { /* HTTP date, e.g. "Thu, 01 Jan 1970 ..." */
        $at = strtotime($header);
        $seconds = $at === false ? 0 : $at - $now;
    }
    if ($seconds <= 0) {
        return IA_SLOW_DOWN_DEFAULT_SECONDS;
    }
    return min($seconds, IA_SLOW_DOWN_MAX_SECONDS);
}

/**
 * ELI5: are we still waiting? Returns the seconds left, or 0.
 */
function iaSlowDownSecondsLeft(): int
{
    return max(0, (int)(getAppSetting(IA_SETTING_SLOW_DOWN_UNTIL, '0') ?? '0') - time());
}

/**
 * ELI5: write down when we may ask again.
 * WHY: the in-request memory is set first, so this request stops even if the
 * database cannot be written; saving it is best-effort.
 */
function _iaNoteSlowDown(?string $retryAfter): void
{
    $until = (string)(time() + _iaRetryAfterSeconds($retryAfter, time()));
    try {
        setAppSetting(getDbMysqli(), IA_SETTING_SLOW_DOWN_UNTIL, $until);
    } catch (\Throwable $e) {
        error_log('[ia_client] could not save the slow-down time: ' . $e->getMessage());
    }
    $memory = &appSettingMemory();
    $memory[IA_SETTING_SLOW_DOWN_UNTIL] = $until;
}

/**
 * ELI5: every request to the Archive goes through here: wait if we were told
 * to, and remember it if we are told now.
 * WHY: one door, so no caller can forget the slow-down rule.
 * `$GLOBALS['ia_test_transport']` replaces the network in tests only; nothing a
 * visitor sends can set it. It is given the time limit too, so a test can model speed.
 *
 * @return array{status:int,bytes:string,retryAfter:?string}|null
 */
function _iaHttpGet(string $url, int $timeoutSeconds, int $maxBytes, ?string $range = null): ?array
{
    if (iaSlowDownSecondsLeft() > 0) {
        return null;
    }
    $transport = $GLOBALS['ia_test_transport'] ?? null;
    $response  = $transport !== null ? $transport($url, $range, $timeoutSeconds) : _iaCurlGet($url, $timeoutSeconds, $maxBytes, $range);
    if ($response !== null && ($response['status'] === 429 || $response['status'] === 503)) {
        _iaNoteSlowDown($response['retryAfter']);
    }
    return $response;
}

/**
 * ELI5: the one actual network round trip this whole file makes.
 * WHY: GET-only (this client has no mutating verb at all — the CI guard
 * asserts zero `CURLOPT_POST`/`CURLOPT_CUSTOMREQUEST`), no redirects
 * (`CURLOPT_FOLLOWLOCATION => false` — house SSRF rule), SSL verified,
 * protocol pinned to the resolved scheme, response read through an
 * ABORTING size-capped write-callback (copies the cuercode/intapps
 * `$writeFn` shape — never buffer an oversized/hostile body first and check
 * its length afterwards). Returns null on ANY transport failure; otherwise
 * the raw status + bytes so callers can distinguish "404" from "timeout"
 * from "200 but empty".
 *
 * @return array{status:int,bytes:string,retryAfter:?string}|null
 */
function _iaCurlGet(string $url, int $timeoutSeconds, int $maxBytes, ?string $range = null): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init();
    if ($ch === false) {
        return null;
    }

    $buf = '';
    $writeFn = static function ($handle, string $chunk) use (&$buf, $maxBytes): int {
        $buf .= $chunk;
        if (strlen($buf) > $maxBytes) {
            return -1; /* aborts the transfer (CURLE_WRITE_ERROR) — the real bound */
        }
        return strlen($chunk);
    };

    $retryAfter = null;
    $headerFn = static function ($handle, string $line) use (&$retryAfter): int {
        if (stripos($line, 'Retry-After:') === 0) {
            $retryAfter = trim(substr($line, strlen('Retry-After:')));
        }
        return strlen($line);
    };

    curl_setopt_array($ch, [
        CURLOPT_HEADERFUNCTION => $headerFn,
        CURLOPT_URL            => $url,
        CURLOPT_PROXY          => '',   /* never via a proxy (#2111): a server proxy variable must not bypass the host check */
        CURLOPT_NOPROXY        => '*',
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json, text/plain, */*'],
        CURLOPT_USERAGENT      => IA_USER_AGENT,
        CURLOPT_CONNECTTIMEOUT => IA_CURL_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => $timeoutSeconds,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false, /* never follow a redirect (SSRF) */
        CURLOPT_PROTOCOLS      => str_starts_with($url, 'https://') ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
        CURLOPT_MAXFILESIZE    => $maxBytes, /* best-effort (Content-Length-aware); the write-callback is the real bound */
        CURLOPT_WRITEFUNCTION  => $writeFn,
    ]);
    if ($range !== null) {
        curl_setopt($ch, CURLOPT_RANGE, $range); /* "from-to", both included */
    }

    $sentAt = microtime(true);
    curl_exec($ch);
    $errno      = curl_errno($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    activityLogOutbound('internet_archive', $httpStatus, $sentAt);

    return _iaCurlOutcome($errno, $httpStatus, $buf, $retryAfter);
}

/**
 * ELI5: what did that request come to?
 * WHY: an aborted transfer (too big, time out) is nothing, EXCEPT a "slow down"
 * answer (429/503): that must be remembered even if its body was too big.
 *
 * @return array{status:int,bytes:string,retryAfter:?string}|null
 */
function _iaCurlOutcome(int $errno, int $status, string $body, ?string $retryAfter): ?array
{
    if ($status === 429 || $status === 503) {
        return ['status' => $status, 'bytes' => '', 'retryAfter' => $retryAfter];
    }
    if ($errno !== 0) {
        return null; /* incl. CURLE_FILESIZE_EXCEEDED / write-callback abort */
    }
    return ['status' => $status, 'bytes' => $body, 'retryAfter' => $retryAfter];
}

/**
 * ELI5: "what does archive.org know about this item?"
 * WHY: GET {base}/metadata/{identifier}. Returns null on: invalid
 * identifier, refused URL, no curl, transport failure, non-200, oversized,
 * body not a JSON object, or the "{}" / no-'files' nonexistent-item shape.
 *
 * @return array|null the decoded metadata array, or null.
 */
function iaFetchMetadata(string $identifier): ?array
{
    if (!iaIdentifierValid($identifier)) {
        return null;
    }
    $resolved = _iaResolveUrl(_iaBaseUrl(), '/metadata/' . rawurlencode($identifier), _iaAllowLoopback());
    if ($resolved === null) {
        return null;
    }
    [$url] = $resolved;

    $resp = _iaHttpGet($url, IA_CURL_TIMEOUT_METADATA, IA_MAX_METADATA_BYTES);
    if ($resp === null || $resp['status'] !== 200) {
        return null;
    }
    $decoded = json_decode($resp['bytes'], true);
    if (!is_array($decoded) || !isset($decoded['files']) || !is_array($decoded['files'])) {
        /* Nonexistent item ("{}") or a malformed body — both null. */
        return null;
    }
    return $decoded;
}

/**
 * ELI5: out of everything archive.org has for this item, which file is the
 * plain-text OCR?
 * WHY: prefers the files[] entry named exactly "<identifier>_djvu.txt";
 * else the first entry with format === 'DjVuTXT'; else the first name
 * ending "_djvu.txt". Validates the eventual host via `_iaDatanodeUrl()`
 * (tries `server`, then `d1`, then `d2`). Skips (returns null) when the
 * declared size exceeds `IA_MAX_FULLTEXT_BYTES` — fail early, never start a
 * doomed transfer.
 *
 * @return array{fileName:string,url:string}|null
 */
function _iaPickFulltextFile(string $identifier, array $metadata): ?array
{
    $files = is_array($metadata['files'] ?? null) ? $metadata['files'] : [];
    if (!$files) {
        return null;
    }

    $exactName = $identifier . '_djvu.txt';
    $picked = null;
    foreach ($files as $f) {
        if (is_array($f) && (string)($f['name'] ?? '') === $exactName) {
            $picked = $f;
            break;
        }
    }
    if ($picked === null) {
        foreach ($files as $f) {
            if (is_array($f) && (string)($f['format'] ?? '') === 'DjVuTXT') {
                $picked = $f;
                break;
            }
        }
    }
    if ($picked === null) {
        foreach ($files as $f) {
            $name = is_array($f) ? (string)($f['name'] ?? '') : '';
            if ($name !== '' && str_ends_with($name, '_djvu.txt')) {
                $picked = $f;
                break;
            }
        }
    }
    if ($picked === null) {
        return null;
    }

    $fileName = (string)($picked['name'] ?? '');
    if ($fileName === '') {
        return null;
    }
    $declaredSize = isset($picked['size']) ? (int)$picked['size'] : 0;
    if ($declaredSize > 0 && $declaredSize > IA_MAX_FULLTEXT_BYTES) {
        return null;
    }

    $dir = (string)($metadata['dir'] ?? '');
    foreach (['server', 'd1', 'd2'] as $hostKey) {
        $host = (string)($metadata[$hostKey] ?? '');
        if ($host === '') {
            continue;
        }
        $url = _iaDatanodeUrl($host, $dir, $fileName);
        if ($url !== null) {
            return ['fileName' => $fileName, 'url' => $url];
        }
    }
    return null;
}

/**
 * ELI5: download one file of an item that has already been checked as open.
 * @param array{fileName:string,url:string} $picked
 */
function _iaDownloadFile(string $identifier, array $picked, int $maxBytes): ?string
{
    $url = _iaDialUrl($identifier, $picked['fileName'], $picked['url']);
    if ($url === null) {
        return null;
    }
    $resp = _iaHttpGet($url, IA_CURL_TIMEOUT_FULLTEXT, $maxBytes);
    return $resp !== null && $resp['status'] === 200 ? $resp['bytes'] : null;
}

/**
 * ELI5: which file holds the words and their places (`_djvu.xml`) for this item?
 * Null when there is none we could take, including a locked book.
 *
 * @return array{fileName:string,size:int,md5:?string,urls:list<string>}|null
 */
function iaPickWordBoxFile(string $identifier, array $metadata): ?array
{
    if (!iaIdentifierValid($identifier) || iaAccessRefusal($metadata) !== null) {
        return null;
    }
    /* The word file of the SAME scan as the text we read: an item can hold several. */
    $text = _iaPickFulltextFile($identifier, $metadata);
    $want = $text !== null && str_ends_with($text['fileName'], '_djvu.txt')
        ? substr($text['fileName'], 0, -4) . '.xml'
        : $identifier . '_djvu.xml';
    $dir  = (string)($metadata['dir'] ?? '');
    foreach ((array)($metadata['files'] ?? []) as $file) {
        if (!is_array($file) || ($file['name'] ?? null) !== $want || (int)($file['size'] ?? 0) > IA_MAX_WORDBOX_BYTES) {
            continue;
        }
        $urls = [];
        foreach (['server', 'd1', 'd2'] as $hostKey) {
            $url = _iaDatanodeUrl((string)($metadata[$hostKey] ?? ''), $dir, $want);
            if ($url !== null && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }
        if ($urls !== []) {
            $md5 = $file['md5'] ?? null;
            return ['fileName' => $want, 'size' => (int)($file['size'] ?? 0),
                'md5' => is_string($md5) && preg_match('/^[a-f0-9]{32}$/i', $md5) === 1 ? strtolower($md5) : null,
                'urls' => $urls];
        }
    }
    return null;
}

/**
 * ELI5: the word-position file (`_djvu.xml`): every word and the box it was
 * found in, used to split a book into hymns (#1766). Not cached: it is large.
 * The book is checked first, exactly as for the text.
 *
 * A file over IA_WORDBOX_PARTS_OVER is read in parts (#2546): one long request stopped
 * at 60 seconds, and the Archive can be slow. A smaller file, or one whose size
 * the Archive does not say, is still one request. Null means the caller uses the plain text.
 *
 * @param int $totalSeconds no new part is asked for after this long
 */
function iaFetchWordBoxes(string $identifier, array $metadata, int $totalSeconds = IA_WORDBOX_TOTAL_SECONDS): ?string
{
    $picked = iaPickWordBoxFile($identifier, $metadata);
    if ($picked === null) {
        return null;
    }
    $size = $picked['size'];
    if ($size > IA_WORDBOX_PARTS_OVER) {
        if ($size > IA_MAX_WORDBOX_BYTES) {
            return null;
        }
        $until = _iaNow() + $totalSeconds;
        $bytes = '';
        $have  = 0;
        while ($have < $size) {
            $part = null;
            /* Each part is tried twice. */
            for ($try = 0; $try < 2 && $part === null; $try++) {
                if (_iaNow() >= $until) {
                    return null;
                }
                $part = iaFetchPart($identifier, $metadata, $picked, $have, min(IA_WORDBOX_PART_BYTES, $size - $have), $good);
                if ($good !== null) {
                    /* Ask that server first from now on, so a dead one is paid for once. */
                    $picked['urls'] = array_values(array_unique(array_merge([$good], $picked['urls'])));
                }
            }
            if ($part === null) {
                return null;
            }
            $bytes .= $part;
            $have = strlen($bytes);
        }
        if ($have !== $size || ($picked['md5'] !== null && md5($bytes) !== $picked['md5'])) {
            return null;
        }
        return $bytes;
    }
    foreach ($picked['urls'] as $url) {
        $bytes = _iaDownloadFile($identifier, ['fileName' => $picked['fileName'], 'url' => $url], IA_MAX_WORDBOX_BYTES);
        if ($bytes !== null) {
            return $bytes;
        }
    }
    return null;
}

/**
 * ELI5: one part of that file, so a slow Archive cannot lose the whole download.
 * The answer must be exactly the bytes asked for: a "part" answer (206), or the
 * whole file (200) only when the whole file was asked for.
 *
 * @param array{fileName:string,size:int,md5:?string,urls:list<string>} $picked from iaPickWordBoxFile()
 * @param ?string $good set to the address (one of $picked['urls']) that gave the part, or null
 */
function iaFetchPart(string $identifier, array $metadata, array $picked, int $from, int $length, ?string &$good = null): ?string
{
    $good = null;
    if ($from < 0 || $length < 1 || iaAccessRefusal($metadata) !== null) {
        return null;
    }
    $whole = $from === 0 && $length === $picked['size'];
    foreach ($picked['urls'] as $url) {
        $dial = _iaDialUrl($identifier, $picked['fileName'], $url);
        if ($dial === null) {
            continue;
        }
        $resp = _iaHttpGet($dial, IA_PART_TIMEOUT, $length, $from . '-' . ($from + $length - 1));
        if ($resp !== null && strlen($resp['bytes']) === $length
            && ($resp['status'] === 206 || ($whole && $resp['status'] === 200))) {
            $good = $url;
            return $resp['bytes'];
        }
    }
    return null;
}

/** The clock for the overall limit; `$GLOBALS['ia_test_clock']` replaces it in tests only. */
function _iaNow(): float
{
    $clock = $GLOBALS['ia_test_clock'] ?? null;
    return $clock !== null ? (float)$clock() : microtime(true);
}

/**
 * ELI5: one page of an open book as a picture, or null when it cannot be had.
 *
 * DETAILED: `$remoteRef` is `{name}_jp2.zip/{name}_jp2/{page}.jp2`, built by this site from the
 * page name, and its zip must still be listed for the book. The picture comes from the item's own
 * server: the archive.org/download address redirects, and redirects are never followed. The book
 * is checked first, so nothing is asked for from a book that is only lent (D-166).
 */
function iaFetchPagePicture(string $identifier, array $metadata, string $remoteRef): ?string
{
    if (!iaIdentifierValid($identifier) || iaAccessRefusal($metadata) !== null
        || preg_match('~^([^/]+_jp2\.zip)/([^/]+_jp2/[^/]+\.jp2)$~', $remoteRef, $part) !== 1) {
        return null;
    }
    $listed = false;
    foreach ((array)($metadata['files'] ?? []) as $file) {
        $listed = $listed || (is_array($file) && ($file['name'] ?? null) === $part[1]);
    }
    $zip   = _iaSanitizePath($part[1]);
    $inner = _iaSanitizePath($part[2]);
    $dir   = _iaSanitizePath((string)($metadata['dir'] ?? ''));
    if (!$listed || $zip === null || $inner === null || $dir === null) {
        return null;
    }
    $query = '/BookReader/BookReaderImages.php?zip=' . $dir . $zip . '&file=' . substr($inner, 1)
        . '&id=' . rawurlencode($identifier) . '&scale=2&rotate=0';

    /* The loopback stand-in used by tests, exactly as _iaDialUrl() decides it. */
    $base  = _iaBaseUrl();
    $parts = parse_url($base);
    $stub  = _iaAllowLoopback() && is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'http'
        && in_array(strtolower((string)($parts['host'] ?? '')), ['127.0.0.1', '::1', 'localhost'], true);

    $urls = [];
    if ($stub) {
        $resolved = _iaResolveUrl($base, $query, true);
        if ($resolved !== null) {
            $urls[] = $resolved[0];
        }
    } else {
        foreach (['server', 'd1', 'd2'] as $hostKey) {
            $host = strtolower(trim((string)($metadata[$hostKey] ?? '')));
            if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host) === 1 && !str_contains($host, '..')
                && str_ends_with($host, IA_DATANODE_SUFFIX) && !in_array('https://' . $host . $query, $urls, true)) {
                $urls[] = 'https://' . $host . $query;
            }
        }
    }
    foreach ($urls as $url) {
        $resp = _iaHttpGet($url, IA_PICTURE_TIMEOUT, IA_MAX_PICTURE_BYTES);
        if ($resp !== null && $resp['status'] === 200 && $resp['bytes'] !== '' && strlen($resp['bytes']) <= IA_MAX_PICTURE_BYTES) {
            return $resp['bytes'];
        }
    }
    return null;
}

/**
 * ELI5: a title search for books. Null when the Archive did not answer.
 *
 * DETAILED: only letters and digits of what was typed reach the query, so it
 * cannot change the query's meaning. Every field of a result may be missing, a
 * single value or a list; the caller copes.
 *
 * @link https://archive.org/advancedsearch.php
 * @return array{total:int,books:list<array<string,mixed>>}|null
 */
function iaSearchTexts(string $words, int $page): ?array
{
    $clean = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $words));
    if ($clean === '') {
        return ['total' => 0, 'books' => []];
    }
    $query = 'q=' . rawurlencode('title:(' . $clean . ') AND mediatype:texts')
        . '&' . implode('&', array_map(static fn(string $f): string => 'fl%5B%5D=' . $f, IA_SEARCH_FIELDS))
        . '&rows=' . IA_SEARCH_ROWS . '&page=' . max(1, min($page, 500)) . '&output=json';
    $resolved = _iaResolveUrl(_iaBaseUrl(), '/advancedsearch.php?' . $query, _iaAllowLoopback());
    if ($resolved === null) {
        return null;
    }
    $resp = _iaHttpGet($resolved[0], IA_CURL_TIMEOUT_METADATA, IA_MAX_SEARCH_BYTES);
    if ($resp === null || $resp['status'] !== 200) {
        return null;
    }
    $found = json_decode($resp['bytes'], true);
    if (!is_array($found) || !is_array($found['response']['docs'] ?? null)) {
        return null;
    }
    return ['total' => (int)($found['response']['numFound'] ?? 0),
        'books' => array_values(array_filter($found['response']['docs'], 'is_array'))];
}

/**
 * ELI5: the address to really ask: the item's own server, or the local test stub.
 */
function _iaDialUrl(string $identifier, string $fileName, string $datanodeUrl): ?string
{
    $baseUrl       = _iaBaseUrl();
    $baseParts     = parse_url($baseUrl);
    $baseScheme    = is_array($baseParts) ? strtolower((string)($baseParts['scheme'] ?? '')) : '';
    $baseHost      = is_array($baseParts) ? strtolower((string)($baseParts['host'] ?? '')) : '';
    $baseIsLoopbackStub = _iaAllowLoopback()
        && $baseScheme === 'http'
        && in_array($baseHost, ['127.0.0.1', '::1', 'localhost'], true);
    if (!$baseIsLoopbackStub) {
        return $datanodeUrl; /* already host-bound to .archive.org via _iaDatanodeUrl() */
    }
    $resolved = _iaResolveUrl($baseUrl, '/download/' . rawurlencode($identifier) . '/' . rawurlencode($fileName), true);
    return $resolved === null ? null : $resolved[0];
}

/**
 * ELI5: actually download the OCR text.
 * WHY: TWO dial branches, both host-bound:
 *   - real archive.org  -> the `_iaDatanodeUrl()` built from metadata (no
 *     redirect needed — it's already the direct file URL).
 *   - fixture-injection seam -> when the configured base URL resolves to a
 *     loopback host AND the loopback knob is on, GET
 *     {base}/download/{identifier}/{fileName} on the SAME stub base (the
 *     stub serves bytes directly, no 302). A loopback stub can never mint
 *     an `.archive.org` datanode name, so this branch is the ONLY way
 *     Phase 1's tests exercise a fetch end-to-end — no live archive.org
 *     call is ever attempted from CI or this sandbox.
 *
 * @return array{text:string,fileName:string,sha256:string,byteSize:int}|null
 */
function iaFetchFulltext(string $identifier, ?array $metadata = null): ?array
{
    if (!iaIdentifierValid($identifier)) {
        return null;
    }
    if ($metadata === null) {
        $metadata = iaFetchMetadata($identifier);
        if ($metadata === null) {
            return null;
        }
    }
    if (iaAccessRefusal($metadata) !== null) {
        return null; /* borrow-only or locked: the text is never asked for (#1766) */
    }
    $picked = _iaPickFulltextFile($identifier, $metadata);
    if ($picked === null) {
        return null;
    }

    $bytes = _iaDownloadFile($identifier, $picked, IA_MAX_FULLTEXT_BYTES);
    if ($bytes === null) {
        return null;
    }

    $text = _iaSanitizeText($bytes);
    return [
        'text'     => $text,
        'fileName' => $picked['fileName'],
        'sha256'   => hash('sha256', $text),
        'byteSize' => strlen($text),
    ];
}

/* =========================================================================
 * CACHE LAYER (D1 option A — RESOLVED, see .claude/ia-ocr-94-plan.md banner)
 *
 * Same discipline as `includes/intapps_client.php`'s D1 handling:
 * `_iaCacheTableExists()` + try/catch `\mysqli_sql_exception` around EVERY
 * `tblIaFetchCache` access. Migrations are web-run, the 3 docroots share ONE
 * MySQL, so "this table doesn't exist yet on this install" is a NORMAL
 * state, and mysqli STRICT (includes/db_mysql.php) makes a missing-table
 * SELECT throw — every access here is gated so an un-migrated install
 * degrades to "fetch direct, uncached", never a 500.
 * ========================================================================= */

/**
 * ELI5: does `tblIaFetchCache` actually exist on this database right now?
 * WHY: memoized per request; fails closed (false) on ANY error.
 */
function _iaCacheTableExists(\mysqli $db): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $stmt = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblIaFetchCache' LIMIT 1"
        );
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $cached = $exists;
    } catch (\Throwable $e) {
        return $cached = false;
    }
}

/**
 * ELI5: write down the result of a fetch attempt, WITHOUT ever erasing a
 * previous good payload just because this attempt failed.
 * WHY: `$payload === null` marks a failed/absent attempt — only
 * `HttpStatus` is touched on that branch. A successful fetch (`$payload`
 * non-null) upserts the full row. Mirrors intapps'
 * `_intappsCommitFetchResult()` invariant. Best-effort — never throws.
 */
function _iaCacheCommit(
    \mysqli $db,
    string $identifier,
    string $kind,
    string $fileName,
    ?string $payload,
    ?int $httpStatus,
    ?string $sha256 = null,
    int $byteSize = 0
): void {
    try {
        if ($payload !== null) {
            $stmt = $db->prepare(
                "INSERT INTO tblIaFetchCache (Identifier, Kind, FileName, HttpStatus, ByteSize, Sha256, Payload, FetchedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    HttpStatus = VALUES(HttpStatus), ByteSize = VALUES(ByteSize),
                    Sha256 = VALUES(Sha256), Payload = VALUES(Payload), FetchedAt = VALUES(FetchedAt)"
            );
            $sha = $sha256 ?? hash('sha256', $payload);
            $stmt->bind_param('sssiiss', $identifier, $kind, $fileName, $httpStatus, $byteSize, $sha, $payload);
            $stmt->execute();
            $stmt->close();
            return;
        }

        /* Failure: bump bookkeeping ONLY — Payload/FetchedAt/ByteSize/Sha256
           are deliberately absent from this UPDATE, so a stale-but-good
           payload from a prior success is never clobbered. */
        $stmt = $db->prepare(
            "INSERT INTO tblIaFetchCache (Identifier, Kind, FileName, HttpStatus)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE HttpStatus = VALUES(HttpStatus)"
        );
        $stmt->bind_param('sssi', $identifier, $kind, $fileName, $httpStatus);
        $stmt->execute();
        $stmt->close();
    } catch (\mysqli_sql_exception $e) {
        /* Cache bookkeeping is best-effort — never blocks the read path. */
    }
}

/**
 * ELI5: get the metadata, from the cache if we have a fresh enough copy,
 * otherwise for real — and remember what we learned either way.
 * WHY: cache-first with a TTL. `$forceRefresh` skips the cache read (the
 * page's "Force re-fetch" checkbox). Un-migrated install (table absent)
 * degrades straight through to `iaFetchMetadata()`, uncached — never throws.
 */
function iaCachedMetadata(\mysqli $db, string $identifier, bool $forceRefresh = false, ?int $maxAge = null): ?array
{
    if (!iaIdentifierValid($identifier)) {
        return null;
    }

    $tableExists = _iaCacheTableExists($db);

    if ($tableExists && !$forceRefresh) {
        try {
            $kind = 'metadata';
            $stmt = $db->prepare(
                "SELECT Payload, FetchedAt FROM tblIaFetchCache
                  WHERE Identifier = ? AND Kind = ? AND FileName = ''
                  LIMIT 1"
            );
            $stmt->bind_param('ss', $identifier, $kind);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row !== null && $row['Payload'] !== null && $row['FetchedAt'] !== null) {
                $age = time() - (int)strtotime((string)$row['FetchedAt'] . ' UTC');
                if ($age < ($maxAge ?? IA_METADATA_TTL_SECONDS)) {
                    $decoded = json_decode((string)$row['Payload'], true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
        } catch (\mysqli_sql_exception $e) {
            $tableExists = false; /* degrade to uncached for the rest of this call */
        }
    }

    $fresh = iaFetchMetadata($identifier);
    if ($tableExists) {
        $json = $fresh !== null ? json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        _iaCacheCommit($db, $identifier, 'metadata', '', is_string($json) ? $json : null, $fresh !== null ? 200 : null);
    }
    return $fresh;
}

/**
 * ELI5: same idea as `iaCachedMetadata()` but for the (much bigger) OCR
 * full-text file, with its own longer TTL.
 *
 * The book is checked FIRST (#1766), as it is NOW: a copy saved while it was
 * open is not served once the Archive has locked it, or when it cannot be
 * checked. `$metadata` is passed only to avoid asking twice. Left out, the Archive
 * is asked live here. A book being read into the inbox passes an answer that may be
 * up to 10 minutes old (the fetch cache's reuse, D-166), and asks live again before
 * it stores any page words.
 *
 * @return array{text:string,fileName:string,sha256:string,fetchedAt:?string}|null
 */
function iaCachedFulltext(\mysqli $db, string $identifier, bool $forceRefresh = false, ?array $metadata = null): ?array
{
    if (!iaIdentifierValid($identifier)) {
        return null;
    }
    $metadata ??= iaCachedMetadata($db, $identifier, true);
    if ($metadata === null || iaAccessRefusal($metadata) !== null) {
        return null;
    }

    $tableExists = _iaCacheTableExists($db);

    if ($tableExists && !$forceRefresh) {
        try {
            $kind = 'fulltext';
            $stmt = $db->prepare(
                "SELECT FileName, Payload, FetchedAt FROM tblIaFetchCache
                  WHERE Identifier = ? AND Kind = ? AND Payload IS NOT NULL
                  ORDER BY FetchedAt DESC LIMIT 1"
            );
            $stmt->bind_param('ss', $identifier, $kind);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row !== null && $row['Payload'] !== null && $row['FetchedAt'] !== null) {
                $age = time() - (int)strtotime((string)$row['FetchedAt'] . ' UTC');
                if ($age < IA_FULLTEXT_TTL_SECONDS) {
                    return [
                        'text'      => (string)$row['Payload'],
                        'fileName'  => (string)$row['FileName'],
                        'sha256'    => hash('sha256', (string)$row['Payload']),
                        'fetchedAt' => (string)$row['FetchedAt'],
                    ];
                }
            }
        } catch (\mysqli_sql_exception $e) {
            $tableExists = false;
        }
    }

    $fresh = iaFetchFulltext($identifier, $metadata);
    if ($tableExists) {
        _iaCacheCommit(
            $db,
            $identifier,
            'fulltext',
            $fresh !== null ? $fresh['fileName'] : '',
            $fresh !== null ? $fresh['text'] : null,
            $fresh !== null ? 200 : null,
            $fresh !== null ? $fresh['sha256'] : null,
            $fresh !== null ? $fresh['byteSize'] : 0
        );
    }
    if ($fresh === null) {
        return null;
    }
    return [
        'text'      => $fresh['text'],
        'fileName'  => $fresh['fileName'],
        'sha256'    => $fresh['sha256'],
        'fetchedAt' => null, /* just fetched this request — no stored FetchedAt to report */
    ];
}

/**
 * ELI5: may results saved from this book be shown? Null means yes; otherwise
 * the sentence to show instead.
 * WHY (#1766): the saved rows hold lines of the book, so the book is checked as
 * it is now. Not reachable, or told to slow down, counts as no. Nothing saved
 * is deleted.
 *
 * @param int $reuseSeconds 0 asks live. Showing and fetching may reuse an answer (#1766 step 5: at
 *            most 10 minutes), and a fetched page picture is stored on that same answer (the plan
 *            allows it). Storing the words and songs, accepting and sending a correction ask live.
 * @return string|null plain text (NOT HTML — escape before printing)
 */
function iaMayShowSaved(\mysqli $db, string $identifier, int $reuseSeconds = 0): ?string
{
    $metadata = iaCachedMetadata($db, $identifier, $reuseSeconds <= 0, $reuseSeconds > 0 ? $reuseSeconds : null);
    if ($metadata === null) {
        return 'The Internet Archive could not be asked whether this book is still open, so the saved '
            . 'results are not shown. Try again later.';
    }
    return iaAccessRefusal($metadata);
}
