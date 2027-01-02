<?php

declare(strict_types=1);

/**
 * iHymns — Activity Log Helper (#535)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Single canonical write API for `tblActivityLog`. Every meaningful
 * action in the system — auth events, admin CRUD, user activity, API
 * requests, system events — calls `logActivity()` so we end up with
 * one consistently-shaped audit trail across the whole codebase.
 *
 * The table is described in `appWeb/.sql/schema.sql`; the columns
 * supporting Result/UserAgent/RequestId/Method/DurationMs were added
 * in `migrate-activity-log-expand.php`.
 *
 * USAGE:
 *   require_once __DIR__ . '/activity_log.php';
 *
 *   logActivity('auth.login', 'user', $userId, ['username' => $u]);
 *   logActivity('song.edit',  'song', $songId, [
 *       'fields' => ['Title','Copyright'],
 *       'before' => ['Title' => 'Old', 'Copyright' => '(c) 2010'],
 *       'after'  => ['Title' => 'New', 'Copyright' => '(c) 2026'],
 *   ]);
 *   logActivity('auth.login', 'user', $username, [
 *       'reason' => 'wrong_password',
 *   ], 'failure');
 *
 * BEST-EFFORT GUARANTEE:
 *   logActivity() never throws and never blocks the caller. On
 *   any failure it writes a one-line `error_log()` entry prefixed
 *   `[activity_log]` and returns. A logging outage will not
 *   degrade a live request.
 *
 * REQUEST CORRELATION:
 *   Every PHP request gets one auto-generated 16-char hex
 *   RequestId on first call. Every subsequent call within the
 *   same request shares it, so admins can pull `WHERE RequestId =
 *   ?` to reconstruct exactly what one HTTP request did.
 *
 * PER-REQUEST FLOOD CAP:
 *   A runaway loop calling `logActivity()` thousands of times
 *   could flood the table. After IHYMNS_LOG_PER_REQUEST_CAP rows
 *   the helper short-circuits silently for the rest of the
 *   request and writes a single warning to error_log. Exempt lines
 *   (see $exemptFromCap) neither stop at the limit nor use it up.
 *
 * PRIVACY:
 *   Callers are responsible for keeping sensitive data out of
 *   `$details`. Project-rules.md documents the policy:
 *     - NEVER log password hashes, plaintext passwords, bearer
 *       tokens, magic-link tokens, or password-reset tokens.
 *     - DO log user_id, username, email, IP, UA — these are
 *       already in the user record.
 *     - For edits, log the field-name list + before/after values,
 *       NOT the entire row.
 *
 * @requires PHP 8.1+ with mysqli
 */

/* #2137 review round 7 (the sixth independent review) — songRelocateIsTransactionFatal(),
   the ONE list of database errors that have already ended the caller's whole
   transaction (a deadlock, a lock wait timeout, MariaDB's 1020). Every catch in
   this file that a song save, the v2 editor, the works or songbooks admin page
   or an importer can reach from inside its transaction starts by passing those
   back to its caller (the full list is in DEV_NOTES.md). Loaded here, at the
   top, so that check can always be a catch's first line. It lives in
   transaction_fatal.php, which loads nothing else (song_relocate.php, its old
   home, also loads the database layer). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // canonical ihymns_environment()
require_once __DIR__ . DIRECTORY_SEPARATOR . 'cloudflare_ranges.php'; // ihymnsIsCloudflareAddress()
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_scrub.php';   // set-list secret scrubbing (#2401)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'request_log_start.php'; // the one request recorder (#2497)

/* =========================================================================
 * DIRECT ACCESS PREVENTION
 * ========================================================================= */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * Checks that repeat on their own every few seconds (#2497, D-204): a successful
 * one adds to a counted line instead of writing a new line. The names are the
 * request line's EntityId. A failed one always gets its own line.
 */
const IHYMNS_COUNTED_CHECKS = [
    'service_poll', 'live_follow_poll', 'live_follow_heartbeat', 'notifications_list',
    'service_code_current', 'service_code_rotate', 'api2:import_zip_status',
];

/** One counted line covers this many seconds (D-204: 10 minutes). */
const IHYMNS_COUNTED_SLOT_SECONDS = 600;

/** Cap on activity-log writes per HTTP request — guards against runaway loops. */
const IHYMNS_LOG_PER_REQUEST_CAP = 200;

/* =========================================================================
 * ENTITY-TYPE OLD↔NEW ALIASES (#1741 P2-B — Musicians rename)
 *
 * ELI5: a logged row's EntityType is a permanent historical fact — a row
 * written before the Musicians rename says 'credit_person' and is NEVER
 * rewritten (rule: history is not rewritten). But a curator filtering
 * /manage/activity-log for "everything about a musician" wants BOTH the
 * old and new rows in one view. This is the ONE shared map that answers
 * "what EntityType values count as this renamed entity" — never
 * re-duplicate this list inline in a filter WHERE clause (rule #35 — a
 * comment saying "keep these in sync" is the failure, not the fix).
 *
 * DETAILED: only 'musician' has a historical alias today (credit_person,
 * from every logActivity()/logActivityError() call written before #1741
 * P2-B landed); the map shape supports a future rename the same way
 * without a new special case elsewhere. Every entity type NOT in this map
 * has never been renamed, so activityLogEntityTypeVariants() returns it
 * unchanged as a single-element list — an exact-match filter, same as
 * before this map existed. Writers (logActivity() callers) always pass
 * the CURRENT canonical key ('musician') — this map is READ-side only,
 * consumed by the activity-log viewer's filter.
 * ========================================================================= */
const ACTIVITY_LOG_ENTITY_TYPE_ALIASES = [
    'musician' => ['musician', 'credit_person'],
];

/**
 * Expand a curator-supplied EntityType filter value into every EntityType
 * string that should match, folding in historical aliases from
 * ACTIVITY_LOG_ENTITY_TYPE_ALIASES. An entity type with no rename history
 * passes through unchanged as a single-element list.
 *
 * @return list<string>
 */
function activityLogEntityTypeVariants(string $entityType): array
{
    return ACTIVITY_LOG_ENTITY_TYPE_ALIASES[$entityType] ?? [$entityType];
}

/**
 * Get (or lazily mint) the per-request correlation ID. Stable for
 * the lifetime of the PHP request; new on the next request.
 *
 * @return string 16-char hex
 */
function activityLogRequestId(): string
{
    static $rid = null;
    /* api.php makes its own id before this file loads; use that one, so the
       reference a visitor is shown is the one in the log. */
    if ($rid === null && !empty($GLOBALS['_ihymnsApiRequestId'])) {
        $rid = (string)$GLOBALS['_ihymnsApiRequestId'];
    }
    if ($rid === null) {
        try {
            $rid = bin2hex(random_bytes(8));
        } catch (\Throwable $_e) {
            /* @lock-check-ignore: the activity log only. */
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 8: the guard here too, although nothing in this try touches the database today — so a later change to it cannot make this catch swallow an error that has ended the transaction */
            /* random_bytes() should not fail on a working PHP; fall
               back to a less-strong but always-available source. */
            $rid = substr(hash('sha256', uniqid('', true) . microtime(true)), 0, 16);
        }
    }
    return $rid;
}

/**
 * Per-request write counter — increments on every successful insert.
 * Used by the flood cap above. Exposed (read-only) for tests.
 */
function activityLogWriteCount(?int $set = null): int
{
    static $count = 0;
    if ($set !== null) $count = $set;
    return $count;
}

/**
 * How many lines this request has used of IHYMNS_LOG_PER_REQUEST_CAP: the
 * lines above less the exempt ones. Exposed for tests.
 */
function activityLogCappedCount(?int $set = null): int
{
    static $count = 0;
    if ($set !== null) $count = $set;
    return $count;
}

/**
 * Resolve the acting user ID for a log row.
 *
 * Order of precedence:
 *   1. explicit `$userId` argument from the caller
 *   2. /manage/ session: $_SESSION['user_id']
 *   3. main-app bearer-token auth: getAuthenticatedUser() if available
 *   4. NULL (unauthenticated / system)
 */
function activityLogResolveUserId(?int $userId): ?int
{
    if ($userId !== null) return $userId > 0 ? $userId : null;

    if (session_status() === PHP_SESSION_ACTIVE
        && isset($_SESSION['user_id'])
        && (int)$_SESSION['user_id'] > 0) {
        return (int)$_SESSION['user_id'];
    }

    if (function_exists('getAuthenticatedUser')) {
        try {
            $u = getAuthenticatedUser();
            if (is_array($u) && !empty($u['Id'])) {
                return (int)$u['Id'];
            }
        } catch (\Throwable $_e) {
            /* @lock-check-ignore: the activity log only. */
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
            /* Best-effort — ignore and fall through. */
        }
    }

    return null;
}

/**
 * Persist one row to tblActivityLog.
 *
 * @param string  $action      Dotted lowercase verb. e.g. 'auth.login',
 *                              'song.edit', 'setlist.share'. Max 50 chars.
 * @param string  $entityType  Logical entity type. e.g. 'song', 'user',
 *                              'songbook', 'setlist'. Max 50 chars; '' OK.
 * @param string  $entityId    Primary key of the affected entity, as a
 *                              string. Max 50 chars; '' OK.
 * @param array   $details     Arbitrary JSON-serialisable context. Common
 *                              shapes:
 *                                edits:    ['fields'=>[],'before'=>[],'after'=>[]]
 *                                failures: ['reason'=>'wrong_password']
 *                                errors:   ['error'=>$e->getMessage(),'code'=>500]
 * @param string  $result      One of 'success' | 'failure' | 'error'.
 * @param int|null $userId     Override acting user (defaults to session/auth).
 * @param int|null $durationMs Wall-clock duration of the logged op.
 * @param bool    $exemptFromCap TRUE: written even after the per-request limit,
 *                              and not counted towards it. For the request
 *                              line (#2497) and for the public-domain
 *                              confirmation lines (includes/pd_confirm.php):
 *                              up to 500 songs at once, and each confirmation
 *                              must be logged (D-019) — a change and its line
 *                              are saved together or not at all. Also the
 *                              empty-section clean-up, one per song (#2506). And
 *                              song.number_reused, the only record of a removed
 *                              song's row an import deleted (D-268).
 * @param string|null $countedBy When set, repeats within 10 minutes by the same
 *                              caller add to one line. The text is what tells
 *                              two counted things apart; it is only hashed.
 * @param bool    $countCallerText FALSE leaves $entityId and the browser text out
 *                              of that mark (refused floods, #2528).
 *
 * @return void Best-effort. It throws only when a transaction was open on
 *              the shared connection as the call began AND the write met an
 *              error that has ended that transaction (a deadlock, a lock wait
 *              timeout, MariaDB's 1020 — songRelocateIsTransactionFatal()):
 *              the caller's save must stop rather than carry on with no
 *              transaction. Outside a transaction it never throws (#2137
 *              review round 8; see the main catch below).
 */
function logActivity(
    string $action,
    string $entityType = '',
    string $entityId   = '',
    array  $details    = [],
    string $result     = 'success',
    ?int   $userId     = null,
    ?int   $durationMs = null,
    bool   $exemptFromCap = false,
    ?string $countedBy = null,
    bool   $countCallerText = true
): void {
    /* A detailed line that failed inside a request that worked: the request line says so. */
    if ($result !== 'success' && !$exemptFromCap && ($GLOBALS['_ihymnsInnerFailure'] ?? '') !== 'error') {
        $GLOBALS['_ihymnsInnerFailure'] = $result;
    }

    /* Per-request flood cap. A logging-induced infinite loop would
       otherwise drown the table; one warning is enough. */
    $capped = !$exemptFromCap && !($countedBy !== null && activityLogCountsRepeats());
    if ($capped && activityLogCappedCount() >= IHYMNS_LOG_PER_REQUEST_CAP) {
        static $warned = false;
        if (!$warned) {
            $warned = true;
            error_log('[activity_log] per-request cap reached (' . IHYMNS_LOG_PER_REQUEST_CAP
                . '); further log calls in this request are dropped.');
        }
        return;
    }
    /* A line was written (or kept): $exempt ones leave the limit untouched. */
    $written = static function () use ($capped): void {
        activityLogWriteCount(activityLogWriteCount() + 1);
        if ($capped) activityLogCappedCount(activityLogCappedCount() + 1);
    };

    /* Validate Result up-front — anything outside the ENUM would
       trigger a strict-mode error on insert. */
    if (!in_array($result, ['success', 'failure', 'error'], true)) {
        error_log('[activity_log] invalid Result "' . $result . '" — coerced to error');
        $result = 'error';
    }

    if ($action === '' || strlen($action) > 50) {
        error_log('[activity_log] invalid action "' . $action . '" — skipped');
        return;
    }

    /* JSON-encode Details. Failed encode (e.g. unicode that doesn't
       round-trip) shouldn't kill the write — fall back to a sentinel. */
    if (!empty($details)) {
        /* #2401 — a set-list edit link (share_id) or any edit-token-shaped value is hashed, and a set-list path
           inside any string loses its secret, whatever the caller passed. */
        $details = activityLogCleanDetails($details);
        $detailsJson = json_encode(
            $details,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        if ($detailsJson === false) {
            $detailsJson = '{"_error":"json_encode_failed"}';
        }
    } else {
        $detailsJson = null;
    }

    /* #2137 review round 8 (the seventh independent review's check 2, the
       lead's decision 3) — is a transaction open on the shared connection?
       Asked ONCE, here, before this function's first database statement:
       a deadlock or MariaDB's 1020 ends the whole transaction before PHP
       sees the error, so asking in the catch would always answer "not
       open". null = not known yet / could not tell, which the catch treats
       as "maybe open". See the main catch at the end for what it decides,
       and dbTransactionIsOpen() (transaction_fatal.php) for how it asks. */
    $transactionOpen = null;
    $db = null;
    try {
        $db = getDbMysqli();
        $transactionOpen = dbTransactionIsOpen($db);

        /* The user and the client address are worked out inside this try (they
           were above it until round 8): both can read the database
           (getAuthenticatedUser(), the IP-reputation cache), so an error there
           must reach the same catch. */
        $resolvedUserId = activityLogResolveUserId($userId);
        /* Real client IP + proxy chain + heuristic indicator (#proxy-vpn).
           Honours CF-Connecting-IP / X-Forwarded-For / X-Real-IP so that
           behind Cloudflare or any reverse proxy the audit trail records
           the actual visitor's IP, not the proxy's. The resolver also
           computes a proxy/VPN indicator + classification detail; both
           columns are NULL on a pre-migration deployment, in which case
           the bind_param below sends them as NULL and MySQL accepts. */
        [$ip, $proxyChain, $proxyInd, $proxyDetail] = activityLogResolveClientIp();
        $proxyDetailJson = $proxyDetail !== null
            ? json_encode($proxyDetail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : null;
        if ($proxyDetailJson === false) $proxyDetailJson = null;

        ['UserAgent' => $ua, 'Method' => $methodTrim, 'RequestId' => $rid, 'Environment' => $environment,
         'RequestPath' => $requestPath, 'Referrer' => $referrer] = _activityLogRequestFacts();

        /* The new IpProxyChain / ProxyVpnIndicator / ProxyVpnDetail
           columns ship via migrate-activity-log-proxy-vpn.php. On
           pre-migration deployments INSERTing into the new column
           list would 1054. Probe once per process and degrade to
           the legacy 11-column INSERT if absent. */
        static $hasProxyCols = null;
        if ($hasProxyCols === null) {
            try {
                $probe = $db->prepare(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE()
                        AND TABLE_NAME   = 'tblActivityLog'
                        AND COLUMN_NAME  = 'ProxyVpnIndicator' LIMIT 1"
                );
                $probe->execute();
                $hasProxyCols = (bool)$probe->get_result()->fetch_row();
                $probe->close();
            } catch (\Throwable $_e) {
                /* @lock-check-ignore: the activity log only. */
                if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
                $hasProxyCols = false;
            }
        }

        /* #1207 — probe for the observability columns (Environment / RequestPath
           / Referrer) added by migrate-activity-log-observability.php. Degrade to
           skipping the group on a pre-migration deploy. Probed once per process. */
        static $hasObsCols = null;
        if ($hasObsCols === null) {
            try {
                $obsProbe = $db->prepare(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE()
                        AND TABLE_NAME   = 'tblActivityLog'
                        AND COLUMN_NAME  = 'Environment' LIMIT 1"
                );
                $obsProbe->execute();
                $hasObsCols = (bool)$obsProbe->get_result()->fetch_row();
                $obsProbe->close();
            } catch (\Throwable $_e) {
                /* @lock-check-ignore: the activity log only. */
                if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
                $hasObsCols = false;
            }
        }

        $actionTrim   = mb_strcut($action,     0, 50, 'UTF-8');
        $entityTrim   = mb_strcut($entityType, 0, 50, 'UTF-8');
        $entityIdTrim = mb_strcut(activityLogScrubEntityId($entityId, $entityType), 0, 50, 'UTF-8');
        $duration     = $durationMs !== null ? max(0, $durationMs) : null;
        $proxyChainTrim = $proxyChain !== null ? mb_strcut($proxyChain, 0, 255, 'UTF-8') : null;
        $proxyIndTrim   = $proxyInd   !== null ? substr($proxyInd,   0, 50)  : null;

        /* #1208 — country snapshot AT log time. Cache + MaxMind-local ONLY on the
           write path (never an external API call — that would add network latency
           to every request); a brand-new uncached IP stays NULL until the
           activity-log viewer backfills it via the API chain. Resolution drift
           over time is exactly why this is snapshotted on the row, not joined. */
        $country = null;
        if ($hasObsCols) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'ip_geolocation.php';
            $geo = ihymnsGeoLookup($ip, false);
            $country = $geo !== null ? $geo['code'] : null;
        }

        /* Build the INSERT dynamically so the column list, placeholder count,
           type string and value list can NEVER drift apart (the #919/#923/#924
           bind-count saga that silently darkened the audit trail). All three are
           derived from ONE ordered set; optional column GROUPS are appended only
           when their migration has run (probed once per process). CreatedAt is
           NOW() (not a placeholder). */
        $cols   = ['UserId', 'Action', 'EntityType', 'EntityId', 'Result', 'Details', 'IpAddress'];
        $types  = 'issssss';
        $values = [$resolvedUserId, $actionTrim, $entityTrim, $entityIdTrim, $result, $detailsJson, $ip];

        if ($hasProxyCols) {
            array_push($cols, 'IpProxyChain', 'ProxyVpnIndicator', 'ProxyVpnDetail');
            $types .= 'sss';
            array_push($values, $proxyChainTrim, $proxyIndTrim, $proxyDetailJson);
        }
        if ($hasObsCols) {
            array_push($cols, 'Environment', 'RequestPath', 'Referrer', 'Country');
            $types .= 'ssss';
            array_push($values, $environment, $requestPath, $referrer, $country);
        }
        array_push($cols, 'UserAgent', 'RequestId', 'Method', 'DurationMs');
        $types .= 'sssi';
        array_push($values, $ua, $rid, $methodTrim, $duration);

        /* #2497 — a counted line: the same caller's repeat in the same 10 minutes
           finds the line by this mark and adds one to it. */
        $onRepeat = '';
        if ($countedBy !== null && activityLogCountsRepeats()) {
            $cols[] = '`RollupKey`';
            $types .= 's';
            $values[] = substr(hash('sha256', implode("\n", [
                /* #2528 — a refused flood: the asked-for name and the browser text are the
                   caller's to vary, so they are left out of the mark (the line keeps the first). */
                $environment, $actionTrim, $entityTrim, $countCallerText ? $entityIdTrim : '', $result,
                (string)$resolvedUserId, $ip, $countCallerText ? $ua : '',
                $countedBy, (string)intdiv(time(), IHYMNS_COUNTED_SLOT_SECONDS),
            ])), 0, 32);
            $onRepeat = ' ON DUPLICATE KEY UPDATE `HitCount` = `HitCount` + 1, `LastAt` = NOW(6)';
        }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $db->prepare(
            /* NOW(6) captures microsecond precision (#1287) when CreatedAt is
               TIMESTAMP(6); on a pre-migration second-granularity column MySQL
               just truncates the fraction, so this is safe before the migration. */
            'INSERT INTO tblActivityLog (' . implode(', ', $cols) . ', CreatedAt) VALUES (' . $placeholders . ', NOW(6))' . $onRepeat
        );
        /* #926 — bindParamSafe throws a context-named error if types/args ever
           drift; here they're built together so they can't, but keep the guard. */
        bindParamSafe('logActivity dynamic INSERT', $stmt, $types, ...$values);
        $stmt->execute();
        $stmt->close();
        $written();
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the activity log only. */
        /* #2137 review round 7 made this catch pass back every error that ends
           a transaction, because the song save writes its activity row INSIDE
           its transaction: swallowing a deadlock there let the save carry on
           with no transaction at all (test-song-save-whole-rollback.php, B4).
           Round 8 (the seventh review's check 2, the lead's decision 3): that
           holds only when a transaction WAS open as this call began. Outside
           one — most often the row a page writes AFTER its work has
           committed (api2.php's create_song, the songbooks page's audit row,
           about a hundred such calls in twelve files, listed in DEV_NOTES) —
           a deadlock or lock wait timeout on the log row has ended nothing
           but that one statement, and passing it back failed a request whose
           work was already saved, inviting a duplicate on retry. So outside a
           transaction this logs and carries on, as before round 7. "Could not
           tell" (null) counts as open. This is why this catch does not start
           with the plain guard; it is on the allow-list of
           tests/php/test-transaction-catch-audit.php with that reason, and
           tests/php/test-activity-log-outside-transaction.php proves both
           sides against a real database. */
        if (songRelocateIsTransactionFatal($e) && $transactionOpen !== false) { throw $e; }
        /* #2497 — the database cannot be reached: keep the line in a private file.
           #2441 — but not while the caller may have a transaction open: losing
           the connection undoes it, and a line written later would say the
           change happened. Keep only when there never was a connection, or the
           server said no transaction was open. */
        if ($e instanceof \mysqli_sql_exception && isDbConnectionFailure($e)
            && ($db === null || $transactionOpen === false)) {
            _activityLogKeepForLater($action, $entityType, $entityId, $detailsJson, $result, $userId, $durationMs);
            $written();
        }
        /* Logging is best-effort. A failure here must not propagate.
           One error_log so admins can spot a sustained outage. */
        error_log('[activity_log] write failed for "' . $action . '": ' . $e->getMessage());
    }
}

/**
 * What a log line says about the request itself, cleaned and cut to the column
 * sizes. Needs no database (#2497: a line kept during an outage uses it too).
 * Environment, RequestPath and Referrer are the #1207 columns.
 *
 * @return array{UserAgent:string, Method:string, RequestId:string, Environment:string, RequestPath:?string, Referrer:?string}
 */
function _activityLogRequestFacts(): array
{
    $reqUriRaw = (string)($_SERVER['REQUEST_URI'] ?? '');
    $qPos      = strpos($reqUriRaw, '?');
    $pathOnly  = $qPos === false ? $reqUriRaw : substr($reqUriRaw, 0, $qPos);
    /* #2401 — scheme, host and path only: another site's search words or login
       details in the Referer must not be stored next to the account and address. */
    $referrer  = activityLogScrubReferrer((string)($_SERVER['HTTP_REFERER'] ?? ''));
    return [
        'UserAgent'   => mb_strcut(mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8'), 0, 500, 'UTF-8'),
        'Method'      => substr(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')), 0, 10),
        'RequestId'   => activityLogRequestId(),
        'Environment' => substr(activityLogEnvironment(), 0, 16),
        'RequestPath' => $pathOnly !== '' ? mb_strcut(mb_scrub(activityLogScrubPath($pathOnly), 'UTF-8'), 0, 512, 'UTF-8') : null,
        /* capped like the path (mb_strcut never splits a multi-byte character, so the INSERT cannot fail on a cut one) */
        'Referrer'    => $referrer !== '' ? mb_strcut(mb_scrub($referrer, 'UTF-8'), 0, 512, 'UTF-8') : null,
    ];
}

/** Put a line the database could not take into the private file (#2497). Never throws. */
function _activityLogKeepForLater(string $action, string $entityType, string $entityId, ?string $detailsJson, string $result, ?int $userId, ?int $durationMs): void
{
    $was = $GLOBALS['_ihymnsDbUnreachable'] ?? false;
    try {
        /* Nothing below may wait for the database again. */
        $GLOBALS['_ihymnsDbUnreachable'] = true;
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log_pending.php';
        [$ip, $proxyChain, $proxyInd, $proxyDetail] = activityLogResolveClientIp();
        $session = session_status() === PHP_SESSION_ACTIVE ? (int)($_SESSION['user_id'] ?? 0) : 0;
        $who = $userId ?? $session;
        $kept = activityLogPendingAdd([
            'At'                => microtime(true),
            'UserId'            => $who > 0 ? $who : null,
            'Action'            => mb_strcut($action, 0, 50, 'UTF-8'),
            'EntityType'        => mb_strcut($entityType, 0, 50, 'UTF-8'),
            'EntityId'          => mb_strcut(activityLogScrubEntityId($entityId, $entityType), 0, 50, 'UTF-8'),
            'Result'            => $result,
            'Details'           => $detailsJson,
            'IpAddress'         => $ip,
            'IpProxyChain'      => $proxyChain !== null ? mb_strcut($proxyChain, 0, 255, 'UTF-8') : null,
            'ProxyVpnIndicator' => $proxyInd !== null ? substr($proxyInd, 0, 50) : null,
            'ProxyVpnDetail'    => $proxyDetail !== null ? (json_encode($proxyDetail, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null) : null,
            'DurationMs'        => $durationMs !== null ? max(0, $durationMs) : null,
        ] + _activityLogRequestFacts());
        if (!$kept) {
            error_log('[activity_log] a line could not be kept: "' . $action . '"');
        }
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the activity log only. */
        error_log('[activity_log] keeping a line failed: ' . $e->getMessage());
    } finally {
        $GLOBALS['_ihymnsDbUnreachable'] = $was;
    }
}

/** Has the counted-lines migration run? Asked once per process (#2497). */
function activityLogCountsRepeats(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $probe = getDbMysqli()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblActivityLog' AND INDEX_NAME = 'uq_RollupKey'"
            );
            $ready = (int)$probe->fetch_row()[0] > 0;
        } catch (\Throwable $_e) {
            /* @lock-check-ignore: the activity log only. */
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
            return false;
        }
    }
    return $ready;
}

/**
 * Resolve the deploy environment for activity-log labelling (#1207):
 * 'alpha' | 'beta' | 'production'. Mirrors infoAppVer.php's canonical
 * DOCUMENT_ROOT-based detection without pulling the whole $app array onto the
 * write path. Cached per process. The shared DB serves all three environments,
 * so this is what lets a log row say which one it came from.
 *
 * @return string One of 'alpha', 'beta', 'production'.
 */
function activityLogEnvironment(): string
{
    /* Delegates to the ONE canonical detector (includes/environment.php). This
       used to be a verbatim copy of ihymns_environment(); kept as a thin wrapper
       so existing callers + the #1207 naming stay put while the detection logic
       lives in a single place (the modularity rule). */
    return ihymns_environment();
}

/**
 * Convenience wrapper for the common "log this server-side
 * exception" pattern. Captures the exception's message + class
 * into Details and tags Result='error' automatically.
 */
function logActivityError(
    string $action,
    string $entityType,
    string $entityId,
    \Throwable $e,
    array $extra = []
): void {
    logActivity(
        $action,
        $entityType,
        $entityId,
        array_merge(
            [
                'error'      => $e->getMessage(),
                'class'      => get_class($e),
                'file'       => basename($e->getFile()),
                'line'       => $e->getLine(),
            ],
            $extra
        ),
        'error'
    );
}

/* =========================================================================
 * IP / PROXY / VPN RESOLUTION
 *
 * Behind any reverse proxy (Cloudflare, AWS ALB, nginx) REMOTE_ADDR
 * is the proxy's IP, not the visitor's. The audit trail must record
 * the real client so a curator triaging suspicious traffic isn't
 * looking at one of three Cloudflare IPs for every request.
 *
 * Resolution chain (first match wins):
 *   1. CF-Connecting-IP            — Cloudflare-fronted requests. Used only
 *      when CF-Ray is also present, the value is an address, and
 *      REMOTE_ADDR is in one of Cloudflare's published ranges
 *      (includes/cloudflare_ranges.php).
 *   2. X-Real-IP                   — common nginx reverse-proxy header.
 *      Trusted only when REMOTE_ADDR looks like a private/loopback
 *      address (the proxy and PHP are on the same host).
 *   3. X-Forwarded-For             — generic proxy chain. First IP in
 *      the chain is the original client; subsequent entries are
 *      intermediaries. Same trust gate as X-Real-IP.
 *   4. REMOTE_ADDR                 — direct connection, no proxy.
 *
 * Heuristic indicator (returned alongside the IP):
 *   - 'cloudflare' — CF-Connecting-IP / CF-Ray present.
 *   - 'xff'        — X-Forwarded-For present, no CF.
 *   - 'datacentre' — REMOTE_ADDR in a known cloud datacentre range
 *                    AND no proxy headers present (suggests a
 *                    cloud-hosted client / scraper).
 *   - 'tor'        — REMOTE_ADDR matches a TOR exit-node entry in
 *                    tblIpReputation (populated by future external
 *                    lookup; null indicator until then).
 *   - 'vpn'        — external lookup classified as VPN (future).
 *   - 'proxy'      — external lookup classified as generic proxy.
 *   - 'none'       — no proxy/vpn signal detected.
 * ========================================================================= */

/**
 * Resolve the real client IP, intermediate proxy chain, and a
 * heuristic proxy/VPN indicator for the current PHP request.
 *
 * Returns a 4-tuple:
 *   [string $clientIp, ?string $proxyChain, ?string $indicator, ?array $detail]
 *
 *   - $clientIp   — best-guess real client IP. Always non-empty for
 *                   real HTTP requests; empty string only when
 *                   REMOTE_ADDR itself is unset (CLI / cron).
 *   - $proxyChain — comma-separated intermediate proxies (last hop
 *                   = proxy that delivered the request to PHP).
 *                   NULL when there's no proxy.
 *   - $indicator  — one of cloudflare / xff / datacentre / tor / vpn
 *                   / proxy / none, or NULL if pre-migration deploys
 *                   want to skip writing the column entirely.
 *   - $detail     — extra context for the JSON column: { source,
 *                   provider?, score?, headers? }. NULL when there's
 *                   nothing to record.
 *
 * Cached for the lifetime of the PHP request — every call from
 * logActivity() within a single request shares one resolution.
 *
 * @return array{0:string,1:?string,2:?string,3:?array}
 */
function activityLogResolveClientIp(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    /* Header reads — every header that any common proxy might
       inject. Most are absent on most requests; this is a cheap
       associative read so the size doesn't matter. */
    $cfConnecting = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    $cfRay        = (string)($_SERVER['HTTP_CF_RAY']           ?? '');
    $xRealIp      = (string)($_SERVER['HTTP_X_REAL_IP']        ?? '');
    $xff          = (string)($_SERVER['HTTP_X_FORWARDED_FOR']  ?? '');

    $clientIp   = $remote;
    $proxyChain = null;
    $indicator  = null;
    $detail     = null;

    if ($cfConnecting !== '' && $cfRay !== ''
        && ihymnsIsCloudflareAddress($remote)
        && filter_var($cfConnecting, FILTER_VALIDATE_IP) !== false) {
        /* Cloudflare-fronted: CF-Connecting-IP carries the original client. */
        $clientIp   = $cfConnecting;
        $proxyChain = $remote;
        $indicator  = 'cloudflare';
        $detail     = [
            'source'  => 'header',
            'headers' => ['cf-connecting-ip' => true, 'cf-ray' => $cfRay],
        ];
    } elseif ($xff !== '' && _activityLogIsTrustedProxyHop($remote)) {
        /* X-Forwarded-For from a trusted reverse proxy. Take the
           first hop (the original client) and record the rest as
           the proxy chain. */
        $hops = array_map('trim', explode(',', $xff));
        $hops = array_values(array_filter($hops, static fn($h) => $h !== ''));
        if (!empty($hops)) {
            $clientIp   = $hops[0];
            $rest       = array_slice($hops, 1);
            $rest[]     = $remote;
            $proxyChain = implode(',', $rest);
            $indicator  = 'xff';
            $detail     = [
                'source'  => 'header',
                'headers' => ['x-forwarded-for' => $xff],
            ];
        }
    } elseif ($xRealIp !== '' && _activityLogIsTrustedProxyHop($remote)) {
        $clientIp   = $xRealIp;
        $proxyChain = $remote;
        $indicator  = 'xff';
        $detail     = [
            'source'  => 'header',
            'headers' => ['x-real-ip' => $xRealIp],
        ];
    }

    /* External / cache-backed lookup (TOR / VPN / datacentre / proxy
       classification beyond what headers tell us). When the helper
       returns a result, it OVERRIDES the header-derived indicator —
       a request that came through Cloudflare AND a TOR exit on the
       client side should be flagged 'tor', not 'cloudflare'. The
       heuristic 'cloudflare' tag is preserved in the detail blob. */
    $reputation = activityLogIpReputation($clientIp);
    if ($reputation !== null) {
        $indicator = $reputation['indicator'] ?? $indicator;
        $detail    = array_merge($detail ?? [], [
            'reputation_provider' => $reputation['provider'] ?? null,
            'reputation_score'    => $reputation['score']    ?? null,
            'reputation_source'   => $reputation['source']   ?? null,
        ]);
    }

    /* Fall back to 'none' when every signal said clean — distinguishes
       "we checked, no proxy" from "we never recorded an indicator on
       this row" (legacy pre-migration). NULL stays NULL only when
       the resolver was called pre-migration AND no header signal
       fired AND the reputation cache returned nothing. */
    if ($indicator === null) {
        $indicator = 'none';
    }

    /* IP-format sanity: cap to the column width (45). For an
       attacker-controlled header that smuggled a comma-separated
       blob through some intermediate proxy that didn't strip it,
       this prevents the cap from flooding the audit row. */
    if (strlen($clientIp) > 45) {
        $clientIp = substr($clientIp, 0, 45);
    }

    return $cache = [$clientIp, $proxyChain, $indicator, $detail];
}

/**
 * Recognise a trusted reverse-proxy hop. Used by the IP resolver to
 * decide whether to honour X-Forwarded-For / X-Real-IP from the
 * given REMOTE_ADDR — those headers are attacker-controllable on
 * any direct connection, so we ONLY trust them when the connecting
 * peer is a known proxy.
 *
 * Trust rules (any one matches):
 *   - Loopback (127.0.0.0/8, ::1) — local reverse proxy on the
 *     same host (very common nginx → php-fpm setup).
 *   - RFC 1918 private ranges — proxy on the same internal network
 *     (typical containerised / k8s deployment).
 *   - APP_CONFIG['trusted_proxies'] — admin-configured external
 *     proxy IPs / CIDRs (out of scope for this PR; future-proofed).
 */
function _activityLogIsTrustedProxyHop(string $ip): bool
{
    if ($ip === '') return false;
    /* Loopback */
    if ($ip === '127.0.0.1' || $ip === '::1' || str_starts_with($ip, '127.')) return true;
    /* RFC 1918 IPv4 private */
    if (str_starts_with($ip, '10.')) return true;
    if (str_starts_with($ip, '192.168.')) return true;
    if (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $ip)) return true;
    /* Unique local IPv6 (fc00::/7) */
    if (preg_match('/^f[cd][0-9a-f]{2}:/i', $ip)) return true;
    return false;
}

/**
 * Read the cached proxy/VPN classification for the given IP, or
 * trigger the external lookup if configured + missing. Returns
 * NULL when there's no cached entry AND no external lookup is
 * configured — the resolver then falls back to header-only
 * heuristics.
 *
 * Per-request memoisation so the same IP isn't re-queried on every
 * logActivity() call within one request.
 *
 * @return array{indicator:string, provider:?string, score:?int, source:string}|null
 */
function activityLogIpReputation(string $ip): ?array
{
    static $cache = [];
    if ($ip === '') return null;
    if (array_key_exists($ip, $cache)) return $cache[$ip];

    /* Cache table read. Returns the latest non-expired row. The
       table itself ships with migrate-activity-log-proxy-vpn.php;
       on pre-migration deploys the SELECT 500s and we degrade to
       null. */
    try {
        $db = getDbMysqli();
        $stmt = $db->prepare(
            'SELECT Indicator, Provider, Score, Source
               FROM tblIpReputation
              WHERE IpAddress = ?
                AND (ExpiresAt IS NULL OR ExpiresAt > NOW())
              LIMIT 1'
        );
        $stmt->bind_param('s', $ip);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && !empty($row['Indicator'])) {
            return $cache[$ip] = [
                'indicator' => (string)$row['Indicator'],
                'provider'  => $row['Provider'] !== null ? (string)$row['Provider'] : null,
                'score'     => $row['Score']    !== null ? (int)$row['Score']       : null,
                'source'    => (string)$row['Source'],
            ];
        }
    } catch (\Throwable $_e) {
        /* @lock-check-ignore: the activity log only. */
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        /* Pre-migration deploy or DB unreachable — fall through to
           the external-lookup attempt and ultimately to null. */
    }

    /* External lookup (IPQualityScore / MaxMind / ipinfo). Disabled
       by default — admin enables via APP_CONFIG['ip_reputation'].
       The lookup is best-effort and writes through to tblIpReputation
       on success so the cost is paid once per IP per TTL window. */
    $result = _activityLogExternalIpLookup($ip);
    if ($result !== null) {
        return $cache[$ip] = $result;
    }

    return $cache[$ip] = null;
}

/**
 * Stub for the external IP-reputation lookup. Reads
 * APP_CONFIG['ip_reputation'] for a configured provider and credentials;
 * returns NULL when nothing is configured (the default state — no
 * external service is wired up yet, so this PR ships heuristic-only
 * coverage).
 *
 * The follow-up integration will plug in IPQualityScore / MaxMind
 * GeoIP2 Anonymous IP / ipinfo.io here. The function signature +
 * return shape are fixed by this PR so the integration is a drop-in.
 *
 * @return array{indicator:string, provider:?string, score:?int, source:string}|null
 */
function _activityLogExternalIpLookup(string $ip): ?array
{
    $cfg = (defined('APP_CONFIG') && is_array(APP_CONFIG))
        ? (APP_CONFIG['ip_reputation'] ?? null)
        : null;
    if (!is_array($cfg) || empty($cfg['enabled']) || empty($cfg['provider'])) {
        return null;
    }
    /* Concrete providers will live in a separate ip_reputation.php
       module so this file doesn't grow third-party HTTP clients.
       Until then, return null and rely on the header heuristic. */
    return null;
}

/* =========================================================================
 * PER-REQUEST ACTIVITY LOG
 *
 * Per the user requirement: "every dynamic request should be logged,
 * including 2xx successes — not just errors." Without this, the audit
 * trail captured edits + auth events + exceptions but never the
 * baseline "this user loaded this page at this time" record. With it,
 * /manage/activity-log can answer questions like "when did this IP
 * last hit /api?action=songs" or "show me every request from
 * suspected-VPN clients in the past 7 days".
 *
 * Volume note: enabled on every entry point that calls
 * installGlobalActivityLogHandlers(). Skipped on static assets
 * (those don't reach PHP). For very chatty endpoints (range-byte
 * media streaming, polling status endpoints) the row count climbs
 * quickly — see project-rules.md retention policy for pruning.
 * ========================================================================= */

/**
 * Register a shutdown handler that writes one tblActivityLog row per
 * dynamic-PHP request, capturing the HTTP status code, method, URL
 * path, duration, and IP/proxy classification.
 *
 * Action shape:
 *   - 'request.success' for 2xx / 3xx
 *   - 'request.failure' for 4xx
 *   - 'request.error'   for 5xx
 *
 * EntityType = $source label (matches installGlobalActivityLogHandlers).
 * EntityId   = the action asked for (activityLogRequestAction()), or ''.
 * Result     = success | failure | error (mirrors the HTTP class).
 * Details    = { status, path, query, duration_ms }
 *
 * A thin call to requestLogStart() (includes/request_log_start.php, #2497):
 * only the first call in a request counts.
 *
 * @param string $source The same label used by
 *                       installGlobalActivityLogHandlers — 'api',
 *                       'index', 'editor_api', 'manage', 'og_image',
 *                       'sitemap', 'song_media'.
 */
/**
 * Redact secret-bearing values from a raw URL query string before it is
 * written to the Activity Log.
 *
 * ELI5: some API URLs carry a secret in the address bar — a live-follow session
 * code, a follow token, a presence token. We log the query string so admins can
 * see what was called, but the SECRET part must be blanked first, or the log
 * itself becomes a place secrets leak from.
 *
 * DETAILED: `installRequestActivityLogger()` records `Details.query` for every
 * request. GET endpoints (`live_follow_poll` / `live_follow_join` /
 * `service_poll`) pass `code` / `token` / `presenceToken` as query parameters,
 * so without scrubbing the raw secret lands in `tblActivityLog` — a standing
 * violation of this file's own header rule ("NEVER log … bearer tokens,
 * magic-link tokens…"). We keep the parameter NAME (so `action=service_poll&
 * presenceToken=[redacted]&since=41` stays forensically useful) and replace the
 * VALUE of any parameter whose name looks credential-like. Deliberately a
 * denylist that errs toward over-redaction — losing a little forensic detail is
 * safe; leaking a token is not (#1492).
 *
 * Pure (no I/O) so it is directly unit-testable
 * (`tests/php/test-activity-log-scrub.php`).
 *
 * @param string $query Raw query string with no leading '?', e.g. `a=1&token=xyz`.
 * @return string       Same string with credential-like values → `[redacted]`.
 * @link https://cwe.mitre.org/data/definitions/532.html  CWE-532: Insertion of Sensitive Information into Log File
 */
function activityLogScrubQuery(string $query): string
{
    if ($query === '') {
        return '';
    }
    // Case-insensitive: a parameter whose NAME contains any of these substrings
    // is treated as secret-bearing. Covers the explicit poll/join params
    // (presenceToken, token, code, state) plus the general credential vocabulary.
    static $secretName = '/token|code|secret|key|password|passwd|auth|signature|otp|nonce|state/i';
    $pairs = explode('&', $query);
    /* A set-list edit link is a 43-character secret that comes back as `id=<token>`; on any set-list action, and
       whenever an id-like value is longer than a plain id, the value is not stored (S5 of the #2401 review). */
    $isSetlistCall = false;
    foreach ($pairs as $pair) {
        /* Both front doors: `action=setlist…` and `page=setlist-shared` (the shared set-list page). */
        if (preg_match('/^(action|page)=setlist/i', rawurldecode($pair)) === 1) {
            $isSetlistCall = true;
        }
    }
    foreach ($pairs as $i => $pair) {
        if ($pair === '') {
            continue;
        }
        $eq    = strpos($pair, '=');
        $name  = $eq === false ? $pair : substr($pair, 0, $eq);
        $value = $eq === false ? '' : substr($pair, $eq + 1);
        if ($eq !== false && $value === '') {
            continue; // `name=` holds nothing, so there is nothing to keep out
        }
        if ($eq !== false && preg_match($secretName, $name)) {
            $pairs[$i] = $name . '=[redacted]';
            continue;
        }
        /* #2401 — typed words and every other free-text value are kept OUT of the
           log. Only a parameter whose name is on the short allow-list of harmless
           ones, with a short plain value, is kept; everything else (a search box's
           `q`, a name, an email address, a bare word) is replaced. The log stays
           useful for fault-finding (which action, which page, which song) without
           holding what a person typed next to their account and network address. */
        $nameKey = strtolower($name);
        if ($eq !== false && isset(ACTIVITY_LOG_ID_KEYS[$nameKey])
            && ($isSetlistCall || strlen($value) > ACTIVITY_LOG_PLAIN_ID_MAX)) {
            $pairs[$i] = $name . '=[removed]';
            continue;
        }
        if ($eq !== false
            && isset(ACTIVITY_LOG_QUERY_KEEP[$nameKey])
            && preg_match(ACTIVITY_LOG_QUERY_SHAPE[$nameKey] ?? '/^[A-Za-z0-9_.:,\-]{1,64}$/D', $value) === 1
            && preg_match('/[0-9]{7,}/', $value) !== 1) {
            continue;
        }
        $pairs[$i] = $eq === false ? '[removed]' : $name . '=[removed]';
    }
    return implode('&', $pairs);
}

/**
 * The only request parameters whose values the request log keeps (#2401). Names
 * are lower-case. Every one carries an id, a page name, a number or a fixed word,
 * never something a person typed. A new parameter is one line here. Keys are the
 * names; the value is unused.
 */
const ACTIVITY_LOG_QUERY_KEEP = [
    'action' => 1, 'page' => 1, 'id' => 1, 'slug' => 1, 'songbook' => 1, 'abbr' => 1, 'number' => 1,
    'song_id' => 1, 'songid' => 1, 'setlistid' => 1, 'limit' => 1, 'offset' => 1, 'since' => 1,
    'range' => 1, 'period' => 1, 'sort' => 1, 'type' => 1, 'platform' => 1, 'scope' => 1,
    'status' => 1, 'surface' => 1, 'source' => 1, 'result' => 1, 'format' => 1, 'include' => 1,
    'lyrics' => 1, 'hemisphere' => 1, 'namespace' => 1, 'entity_type' => 1, 'entity_id' => 1,
    'request_id' => 1, 'ids' => 1, 'date' => 1, 'country' => 1,
];

/** A plain lower-case word: the only shape an action or page name has. */
const ACTIVITY_LOG_PLAIN_WORD = '/^[a-z][a-z0-9_-]{0,40}$/D';

/**
 * Parameters with a tighter shape than the general one: anything else in them is
 * something a person (or a probe) typed, so it is replaced. `since` is a number
 * or a date, optionally with a time.
 */
const ACTIVITY_LOG_QUERY_SHAPE = [
    'action' => ACTIVITY_LOG_PLAIN_WORD,
    'page'   => '/^(?:[a-z][a-z0-9_-]{0,40}|[0-9]{1,4})$/D',   /* a page name, or a list's page number */
    'limit'  => '/^[0-9]+$/D',
    'offset' => '/^[0-9]+$/D',
    'number' => '/^[0-9]+$/D',
    'since'  => '/^(?:[0-9]+(?:\.[0-9]+)?|[0-9]{4}-[0-9]{2}-[0-9]{2}(?:T[0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?Z?)?)$/D',
];

/** Parameter names that carry an id (never a typed word); a long value or a set-list call drops the value (S5). */
const ACTIVITY_LOG_ID_KEYS = ['id' => 1, 'setlistid' => 1, 'entity_id' => 1, 'ids' => 1, 'song_id' => 1, 'songid' => 1, 'slug' => 1];

/**
 * Reduce a Referer header to scheme, host and path (#2401). The query and fragment
 * can hold another site's search words, and login details in the address are never
 * wanted. Returns '' for anything that is not a plain web address.
 *
 * @param string $referrer The raw Referer header value.
 * @return string          `scheme://host[:port]/path`, or ''.
 * @link https://www.php.net/manual/en/function.parse-url.php
 */
function activityLogScrubReferrer(string $referrer): string
{
    if ($referrer === '') {
        return '';
    }
    $parts = parse_url($referrer);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return '';
    }
    $out = $scheme . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $out .= ':' . (int)$parts['port'];
    }
    $out .= activityLogScrubPath((string)($parts['path'] ?? ''));
    return $out;
}

/**
 * The action a request asked for, for the line's EntityId (#2497): `song_detail`,
 * `page:home`, or on admin pages `songbooks:create`. Only a short plain word is
 * kept; anything else reads as `other`. Read from the address or the form, never
 * from a JSON body.
 */
function activityLogRequestAction(string $source): string
{
    $word = static function (mixed $value): string {
        if ($value === null || $value === '') {
            return '';
        }
        return is_string($value) && preg_match(ACTIVITY_LOG_PLAIN_WORD, $value) === 1 ? $value : 'other';
    };
    $action = $word($_GET['action'] ?? $_POST['action'] ?? null);
    if ($source === 'manage') {
        return $action === '' ? '' : basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '.php') . ':' . $action;
    }
    if ($action !== '') {
        return $action;
    }
    $page = $word($_GET['page'] ?? null);
    return $page === '' ? '' : 'page:' . $page;
}

/**
 * TRUE when `$action` is one the API really serves, read from api.php itself so
 * there is no second list to keep (#2528). Only asked about a refused request.
 * An unreadable file answers FALSE, which folds the name with the unknown ones.
 */
function activityLogIsApiAction(string $action): bool
{
    static $known = null;
    if ($known === null) {
        preg_match_all(
            '/(?:\bcase\s+|\$action\s*===\s*)\'([A-Za-z0-9_-]+)\'/',
            (string)@file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'api.php'),
            $found
        );
        $known = array_flip($found[1]);
    }
    return isset($known[$action]);
}

/**
 * Write the one per-request line (#535). Split out of the shutdown function so a
 * test can run it against a real database (#2401). Never throws.
 *
 * @param string $source    Which front door this is ('api', 'web', ...).
 * @param float  $startedAt microtime(true) when the request began.
 * @param int|null $durationMs How long it took, if already measured.
 * @param int|null $userId     Who it was, if already worked out.
 * @param array{0:string,1:string}|null $outcome What code reported about the
 *                             request (activityLogOutcome()): [result, reason].
 *                             The worse of this and the HTTP status wins.
 */
function activityLogWriteRequestLine(
    string $source,
    float $startedAt,
    ?int $durationMs = null,
    ?int $userId = null,
    ?array $outcome = null
): void {
    try {
        $status = http_response_code();
        if ($status === false) $status = 200;
        $statusInt = (int)$status;
        $result = match (true) {
            $statusInt >= 500 || ($outcome[0] ?? '') === 'error'   => 'error',
            $statusInt >= 400 || ($outcome[0] ?? '') === 'failure' => 'failure',
            default                                                => 'success',
        };
        $action   = 'request.' . $result;
        $duration = $durationMs ?? (int)round((microtime(true) - $startedAt) * 1000);
        $path = (string)($_SERVER['REQUEST_URI'] ?? '');
        /* Strip query string for the `path` field; preserve in
           its own field so common queries are filterable. */
        $qpos  = strpos($path, '?');
        $query = $qpos !== false ? substr($path, $qpos + 1) : '';
        $path  = $qpos !== false ? substr($path, 0, $qpos)   : $path;

        $extra = [];
        if ($outcome !== null) {
            $extra['outcome'] = $outcome[1];
        }
        if ($result === 'success' && !empty($GLOBALS['_ihymnsInnerFailure'])) {
            $extra['inner'] = $GLOBALS['_ihymnsInnerFailure'];
        }

        $asked = activityLogRequestAction($source);
        /* D-204: a successful repeat check is counted; a failed one has its own
           line. Other refused-for-too-often calls are counted too, so a flood of
           them cannot fill the table. */
        $countedBy = null;
        $isCheck = in_array($asked, IHYMNS_COUNTED_CHECKS, true);
        if ($isCheck && $result === 'success' && !isset($extra['inner'])) {
            $who = [(string)$statusInt];
            foreach (['presenceToken', 'token', 'code', 'sessionId', 'job_id'] as $name) {
                $who[] = is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
            }
            $countedBy = implode("\n", $who);
        } elseif (!$isCheck && $statusInt === 429) {
            /* None of those values here: a flood that changes a token or code
               each time would otherwise be a line each. A real API action is
               kept apart, so its name is not lost; there are only so many of
               them. Made-up names are folded together (#2528). */
            $countedBy = (string)$statusInt
                . ($source === 'api' && activityLogIsApiAction($asked) ? "\n" . $asked : '');
        }

        logActivity(
            $action,
            $source,
            $asked,
            [
                'status'      => $statusInt,
                'path'        => mb_strcut(activityLogScrubPath($path), 0, 255, 'UTF-8'),
                /* #1492 — scrub credential-bearing query params (session
                   codes, follow/presence tokens) BEFORE the 255-cap so a
                   secret truncated mid-value can never survive. #2401 — the
                   same call now also removes typed search words and every
                   other free-text value. */
                'query'       => mb_strcut(activityLogScrubQuery($query), 0, 255, 'UTF-8'),
                'duration_ms' => $duration,
            ] + $extra,
            $result,
            $userId,
            $duration,
            true,
            $countedBy,
            $isCheck || $statusInt !== 429
        );
    } catch (\Throwable $_e) {
        /* Per-request logger must never compound an existing
           failure. Best-effort. */
    }
}

function installRequestActivityLogger(string $source): void
{
    requestLogStart($source);
}

/**
 * Undo a transaction the request left open, so the request line is not undone
 * with it (#2497). The database would undo it anyway when the request ends.
 * Uses the connection only if the request made one.
 */
function activityLogRollbackLeftOpen(): void
{
    $db = $GLOBALS['_mysqliConnection'] ?? null;
    if (!$db instanceof \mysqli) {
        return;
    }
    try {
        if (dbTransactionIsOpen($db) !== false) {
            $db->rollback();
        }
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the request is over and nothing will be committed. */
        /* The connection cannot be used; the line is written on a new one. */
        $GLOBALS['_mysqliConnection'] = null;
    }
}

/** Entry points whose callers read JSON, whatever has been declared so far. */
const ACTIVITY_LOG_JSON_SOURCES = ['api', 'editor_api', 'song_media', 'og_image', 'sitemap'];

/**
 * The general answer a visitor gets after a crash: what to send, in which
 * format. Nothing about the error goes into it, only the request id.
 *
 * @param string   $contentType The response's declared Content-Type, or ''.
 * @param string[] $sources     Every source installed for this request.
 * @param bool     $sent        Whether part of the response has already gone.
 * @return array{type:string,body:string}|null  null = add nothing (a partly
 *              sent file, picture or feed cannot take extra text).
 */
function activityLogCrashReply(string $contentType, array $sources, bool $sent, bool $ajax = false): ?array
{
    $type = strtolower($contentType);
    $isJson = str_contains($type, 'json');
    $isHtml = str_contains($type, 'text/html');
    if ($sent) {
        /* PHP's own default type is HTML, so a JSON source with no declared
           type keeps the JSON trailer it has always had. */
        if (!$isJson && !$isHtml && $type !== '') return null;
    }
    /* A declared JSON answer, or a JSON source (these have always answered a
       fatal error in JSON), or a script's request with nothing declared. */
    $json = $isJson || (!$isHtml && (
        array_intersect($sources, ACTIVITY_LOG_JSON_SOURCES) !== []
        || ($ajax && $type === '')
    ));
    $rid = activityLogRequestId();
    if ($json) {
        return [
            'type' => 'application/json; charset=UTF-8',
            'body' => (string)json_encode(['error' => 'Internal server error', 'request_id' => $rid]),
        ];
    }
    return [
        'type' => 'text/html; charset=UTF-8',
        'body' => '<p role="alert">Something went wrong. Please try again. Reference: <code>'
                  . htmlspecialchars($rid, ENT_QUOTES, 'UTF-8') . '</code></p>',
    ];
}

/**
 * Send that general answer, once per request. An entry point with its own crash
 * answer sets $GLOBALS['_ihymnsCrashAnswered'] so nothing is sent twice.
 */
function activityLogSendCrashMessage(): void
{
    if (!empty($GLOBALS['_ihymnsCrashAnswered'])) return;
    $GLOBALS['_ihymnsCrashAnswered'] = true;

    $contentType = '';
    foreach (headers_list() as $header) {
        if (stripos($header, 'Content-Type:') === 0) {
            $contentType = trim(substr($header, 13));
        }
    }
    $sent  = headers_sent();
    $reply = activityLogCrashReply(
        $contentType,
        (array)($GLOBALS['_ihymnsCrashSources'] ?? []),
        $sent,
        !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
    );
    if ($reply === null) return;

    if (!$sent) {
        /* Drop half-built JSON so the answer stays one valid document. */
        if (str_starts_with($reply['type'], 'application/json')) {
            while (ob_get_level() > 0 && @ob_end_clean()) { /* each buffer */ }
        }
        http_response_code(500);
        header_remove('Content-Length');
        header('Content-Type: ' . $reply['type']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $reply['body'];
    } else {
        echo "\n\n" . $reply['body'];
    }
}

/**
 * Install global PHP error handlers that mirror every uncaught
 * \Throwable + every fatal-class PHP error into tblActivityLog.
 *
 * Without this, an uncaught exception or PHP fatal in any request
 * never reaches the audit trail — only error_log catches it,
 * which lives outside the curator-visible /manage/activity-log
 * surface. Curators triaging a 500 should be able to find every
 * incident from the same UI, regardless of whether the failing
 * code happened to wrap itself in a try/catch.
 *
 * Two handlers are registered:
 *   1. set_exception_handler — fires on any uncaught \Throwable.
 *      Logs `uncaught.throwable` with class + message + file/line.
 *   2. register_shutdown_function — fires on PHP fatals (parse,
 *      out-of-memory, type-error during property init, etc.) that
 *      don't surface as catchable throwables. Logs `fatal.php_error`.
 *
 * Both handlers are best-effort — wrapped in their own try/catch so
 * a logging-time failure cannot compound the original error or stop
 * the response from being emitted. The shutdown handler also
 * cooperates with any prior shutdown handler (e.g. api.php's JSON
 * 500 emitter) — order is "first registered, first run", so any
 * earlier-registered response emitter still controls the body; we
 * only add the audit row.
 *
 * Idempotent — calling twice replaces the previous handler with
 * one that has the same source label, but doesn't double-log.
 *
 * @param string $source The `EntityType` to record. Use a stable
 *                       identifier of the entry point so curators
 *                       can filter — e.g. 'api', 'editor_api',
 *                       'manage'. Anything ≤ 50 chars.
 *
 * @return void
 */
function installGlobalActivityLogHandlers(string $source): void
{
    /* Per-request shutdown logger — writes one Action='request.*'
       row at end of every dynamic request. Installed alongside the
       throwable/fatal handlers below so a single
       installGlobalActivityLogHandlers() call covers both the
       "every successful 2xx" and "every uncaught exception" cases.
       Idempotent — see installRequestActivityLogger(). */
    installRequestActivityLogger($source);

    /* PHP must not print its own error text into a response. Left alone when
       the opt-in debug mode (includes/debug_mode.php) is on. */
    if (PHP_SAPI !== 'cli' && empty($GLOBALS['_ihymnsDebugModeOn'])) {
        @ini_set('display_errors', '0');
    }
    $GLOBALS['_ihymnsCrashSources'][] = $source;

    /* Probe the currently-registered exception handler so we can
       chain to it — important on /api.php which registers its own
       JSON-emitting handler EARLIER in the bootstrap. We swap a
       temp closure in to read the previous handler back, then
       restore so our real handler can wrap it. set_exception_handler
       returns the prior handler (or null) when called. */
    $prevExceptionHandler = set_exception_handler(static function (): void {});
    restore_exception_handler();
    set_exception_handler(function (\Throwable $e) use ($source, $prevExceptionHandler): void {
        /* The request line must say "error" even if part of the answer has gone out as 200. */
        activityLogOutcome('error', 'unhandled_exception');
        try {
            logActivityError(
                'uncaught.throwable',
                $source,
                '',
                $e,
                ['request_id' => activityLogRequestId()]
            );
        } catch (\Throwable $_) {
            /* Logging itself failed — swallow so we still hand
               off to whatever prior handler wanted to emit a
               response. */
        }
        if ($prevExceptionHandler !== null) {
            /* Hand control back to the prior handler so its
               response-emission path runs unchanged. */
            try {
                ($prevExceptionHandler)($e);
            } catch (\Throwable $_) { /* ignore */ }
        } else {
            /* No prior handler: keep the detail in the server log and send
               the general message. */
            error_log(
                '[activity_log rid=' . activityLogRequestId() . '] uncaught throwable in '
                . $source . ': ' . get_class($e) . ': ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()
            );
            activityLogSendCrashMessage();
        }
    });

    /* Shutdown handler for fatal-class errors (E_ERROR, E_PARSE,
       E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR). These are NOT
       catchable as throwables — they only surface via error_get_last
       at shutdown. */
    register_shutdown_function(function () use ($source): void {
        /* An earlier handler that answered may have raised a warning since,
           which replaces error_get_last(); it leaves the fatal error here. */
        $err = $GLOBALS['_ihymnsFatalError'] ?? error_get_last();
        $fatalMask = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
        if (!$err || !($err['type'] & $fatalMask)) return;

        $msg  = (string)($err['message'] ?? '');
        $file = basename((string)($err['file'] ?? '?'));
        $line = (int)($err['line'] ?? 0);

        try {
            logActivity(
                'fatal.php_error',
                $source,
                '',
                [
                    'message'    => $msg,
                    'file'       => $file,
                    'line'       => $line,
                    'type'       => (int)($err['type'] ?? 0),
                    'request_id' => activityLogRequestId(),
                ],
                'error'
            );
        } catch (\Throwable $_) {
            /* Best-effort — a logging failure during shutdown
               cannot be allowed to interfere with the response. */
        }

        /* #929 — answer with a general message in the source's own format.
           The detail is in the log, under the same request id. */
        error_log(
            '[activity_log rid=' . activityLogRequestId() . '] fatal in ' . $source
            . ': ' . $msg . ' @ ' . $file . ':' . $line
        );
        activityLogSendCrashMessage();
    });
}
