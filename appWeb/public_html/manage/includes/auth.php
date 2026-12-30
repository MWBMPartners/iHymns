<?php

declare(strict_types=1);

/**
 * iHymns — Authentication Middleware
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Session-based authentication for the /manage/ admin area.
 * Provides login, logout, session validation, and user management.
 *
 * USAGE:
 *   require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
 *   requireAuth();  // Redirects to login if not authenticated
 *
 * @requires PHP 8.5+
 */

/* =========================================================================
 * DIRECT ACCESS PREVENTION
 * ========================================================================= */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* #2137 review round 7 (the sixth independent review) — songRelocateIsTransactionFatal(),
   the ONE list of database errors that have already ended the caller's whole
   transaction (a deadlock, a lock wait timeout, MariaDB's 1020). Every catch in
   this file that a song save, the v2 editor, the works or songbooks admin page
   or an importer can reach from inside its transaction starts by passing those
   back to its caller (the full list is in DEV_NOTES.md). Loaded here, at the
   top, so that check can always be a catch's first line. It lives in
   transaction_fatal.php, which loads nothing else (song_relocate.php, its old
   home, also loads the database layer). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

/* App configuration constants — defines APP_CONFIG used by head-libs.php
   and other shared partials. Loaded FIRST in the admin bootstrap so
   every /manage/* page has APP_CONFIG available transitively without
   each page (or each shared partial) having to require it itself.
   Without this, head-libs.php's `APP_CONFIG['libraries']['bootstrap']`
   read fatals on PHP 8+ (undefined constant), halting output mid-stream
   right after `<title>` and producing a near-blank /manage/login page —
   the symptom that surfaced once an idle rule (#531, now the D-105 "sign-in
   length" setting) started sending people back to the login form. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'config.php';

/* On-demand debug mode (#507 / #509) — wire as early as possible so a
   fatal in db.php, the auth bootstrap, or the page itself surfaces in
   the response instead of producing a silent blank page. Every manage
   page requires this file first, so this hook covers the whole admin
   surface in one place. Honoured only on Alpha/Beta with both
   `?_debug=1` and `?_dev=1` (or the cookie set by either), and only
   for a signed-in administrator. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'debug_mode.php';
enableDebugModeIfRequested();

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'db_mysql.php';

/* Cross-subdomain `ihymns_auth` cookie helpers (#1377/#1376) — the SAME file
   api.php uses. On a successful /manage login we mint an `ihymns_auth` API
   token + cookie so the admin is recognised on the PUBLIC app too (full
   access + the maintenance bypass in includes/maintenance.php). Without this,
   a /manage sign-in only sets the path-scoped `ihymns_manage_session` cookie,
   which never reaches the public site, so the admin is gated there (the
   owner-reported "can't verify changes outside /manage during maintenance"
   bug). setAuthTokenCookie() / clearAuthTokenCookie() come from here. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'auth_cookie.php';

/* Entitlement helpers — paired with this file as the canonical /manage/
   bootstrap per the modularity rule in .claude/CLAUDE.md ("Auth + CSRF
   + role + entitlement checks → manage/includes/auth.php + includes/
   entitlements.php"). Loading it here means shared partials such as
   admin-nav.php / admin-links.php — which call userHasEntitlement()
   transitively — work everywhere this bootstrap runs, instead of each
   admin page having to remember its own entitlements.php require. The
   helper file is just const definitions + pure functions, so it's
   side-effect-free apart from a direct-access guard. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'entitlements.php';

/* Themed admin error screens (permission refused / form timed out). Loaded here
   for the same reason as entitlements.php above: every admin page requires
   this bootstrap first, so adminDeny() / adminDenyEntitlement() /
   adminDenyCsrf() are available everywhere without each page having to
   remember its own require. Replaces the bare "403 — <key> required" and
   "Invalid CSRF token" echoes the pages used to print. Presentation only —
   every page still makes its own allow/deny decision. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin-error.php';

/* Activity log helper (#535) — every auth event below writes one row
   via logActivity(). Loaded here so the helper is available as soon
   as anything in the /manage/ stack runs. Best-effort, never throws. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'activity_log.php';

/* Shared rate-limit helpers (#1027) — attemptLogin() below shares the
   per-account login bucket with api.php's auth_login via authLoginAcctKey()
   + checkRateLimit()/recordRateLimitHit(). require_once dedupes (api.php
   already pulls this file into API requests; a /manage page load is a
   separate request that needs it loaded here). Pure function defs + a
   direct-access guard, so loading it in the bootstrap is side-effect-free. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'rate_limit.php';
/* The ONE sign-in token maker (C3, epic #2180). mintCrossSurfaceAuthToken() and
   _completeEmailLoginTxn() below both make tokens through apiTokenMint(), so it
   must be loaded whenever this bootstrap is. Pure function and constant
   definitions, so loading it here is side-effect-free. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
          . DIRECTORY_SEPARATOR . 'api_tokens.php';
/* Mirror every uncaught \Throwable + PHP fatal across the entire
   /manage/* admin surface into tblActivityLog. Every admin page
   requires this auth bootstrap first, so installing the global
   handler here covers all of them — schema-audit, organisations,
   musicians, songbooks, setup-database, etc. — without each
   page having to remember to register its own. */
installGlobalActivityLogHandlers('manage');

/* Content-Security-Policy for the /manage/* admin area (#1906). The enforcing
   nonce CSP lives only in index.php, which never serves /manage/* — so admin
   pages shipped ZERO CSP. This emits a GENUINE, ZERO-BREAKAGE policy from the
   one shared admin bootstrap every page requires before output (incl. the
   bespoke-head editor pages).

   Deliberately only the directives that constrain NOTHING the browser loads by
   default — no `default-src`, `script-src` or `style-src` — because the admin
   surface is inline-heavy (86 inline <script>, 61 inline handlers, 241 inline
   style= attrs) and has NO client error monitor (rule #1587), so a mis-scoped
   fetch directive would break a page SILENTLY. These four have no inline or
   asset-load dependency and cannot break any admin resource:
     - object-src 'none'      blocks legacy plugin (<object>/<embed>) XSS
     - base-uri 'self'        blocks a <base> tag redirecting relative URLs
     - form-action 'self'     blocks form-hijack POSTing admin creds off-site
     - frame-ancestors 'self' blocks click-jacking the admin UI in an iframe
   Tightening script-src/style-src needs the nonce refactor (rewrite the 61
   inline handlers + nonce the 86 scripts) — tracked separately on #1906.
   Guarded on !headers_sent() so an unusual early-output caller can't fatal. */
if (!headers_sent()) {
    header("Content-Security-Policy: object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
}

/* =========================================================================
 * SESSION CONFIGURATION
 * ========================================================================= */

/** Session lifetime in seconds (24 hours) */
define('SESSION_LIFETIME', 86400);

/** Cookie name for the session */
define('SESSION_COOKIE', 'ihymns_manage_session');

/**
 * Idle window for /manage/ sessions (#531, changed by D-105 / #2395).
 *
 * ELI5: how long someone may leave the admin area unused before they must type
 * their password again. It used to be a fixed 30 minutes, but anyone with the
 * 30-day sign-in was let straight back in anyway, so the rule only broke forms
 * left open in other tabs. The default is now 30 days since last use, and an
 * admin can change it (setting `admin_idle_timeout_minutes`, 5 minutes to 30
 * days) without a code change.
 *
 * Detail: the longest useful value is 30 days, the life of the sign-in cookie; a
 * longer number could never be honoured, so it counts as 30 days (the settings
 * card refuses it and says so).
 */
const ADMIN_IDLE_DEFAULT_SECONDS = 30 * 86400;

/** The longest limit that means anything: the 30-day life of the sign-in itself. */
const ADMIN_IDLE_MAX_SECONDS = 30 * 86400;

/** The tblAppSettings key (minutes). Written only by /manage/configuration. */
const ADMIN_IDLE_SETTING_KEY = 'admin_idle_timeout_minutes';

/** How often (seconds) an open admin session re-checks that its sign-in still exists. */
const ADMIN_TOKEN_RECHECK_SECONDS = 60;

/**
 * How long (seconds) an admin session lives WITHOUT a stored sign-in behind it. A correct password whose new
 * sign-in row could not be saved (a database hiccup) still gets the person in, for this short time only; after
 * it, the normal "is the sign-in still alive?" check applies again (re-check finding 3, #2395, D-106).
 */
const ADMIN_PASSWORD_ONLY_SECONDS = 7200;

/** Turn the raw setting text into seconds — PURE (tested). Bad values → default; too long → 30 days. */
function adminIdleLimitFromSetting(?string $raw): int
{
    $raw = trim((string)$raw);
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 9) {
        return ADMIN_IDLE_DEFAULT_SECONDS;
    }
    $minutes = (int)$raw;
    if ($minutes < 5) {
        return ADMIN_IDLE_DEFAULT_SECONDS;
    }
    return min($minutes * 60, ADMIN_IDLE_MAX_SECONDS);
}

/**
 * The limit in seconds for THIS session. It is read from the setting when the
 * session is created (login or silent sign-back-in, which already talk to the
 * database safely), and kept in the session, so ordinary page loads — including
 * ones inside a save's database transaction — never need an extra query. A
 * changed setting therefore reaches a session the next time it is created.
 */
function adminIdleLimitSeconds(): int
{
    $v = (int)($_SESSION['admin_idle_limit'] ?? 0);
    return $v >= 300 ? $v : ADMIN_IDLE_DEFAULT_SECONDS;
}

/**
 * Has the "last used for admin" column been added yet (migration card
 * "Admin sign-in last-used time")? Cached for the request; pass true to re-ask.
 * Without it the site behaves as before: the long cookie signs people back in.
 */
function adminTokenColumnReady(\mysqli $db, bool $recheck = false): bool
{
    static $ready = null;
    if ($ready === null || $recheck) {
        try {
            $stmt = $db->prepare(
                'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
            );
            $t = 'tblApiTokens'; $c = 'AdminLastUsedAt';
            $stmt->bind_param('ss', $t, $c);
            $stmt->execute();
            $ready = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
        } catch (\Throwable $e) {
            if (songRelocateIsTransactionFatal($e)) { throw $e; }
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Read the raw "sign-in length" setting with the connection we already have. Its own
 * try/catch (small item 3, #2395): a failure here must never break a sign-in or an
 * adoption, it just means "use the default". An error that ended the caller's
 * transaction is still re-thrown.
 */
function adminIdleSettingRaw(\mysqli $db): ?string
{
    try {
        $key  = ADMIN_IDLE_SETTING_KEY;
        $stmt = $db->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $row === null ? null : (string)$row[0];
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[manage/auth] adminIdleSettingRaw failed: ' . $e->getMessage());
        return null;
    }
}

/** Stamp "this sign-in opened an admin page just now". Never throws (apart from a transaction-ending error). */
function adminTokenMarkUsed(\mysqli $db, string $tokenHash): void
{
    try {
        if (!adminTokenColumnReady($db)) {
            return;
        }
        $now  = gmdate('Y-m-d H:i:s');
        $stmt = $db->prepare('UPDATE `tblApiTokens` SET `AdminLastUsedAt` = ? WHERE `Token` = ?');
        $stmt->bind_param('ss', $now, $tokenHash);
        $stmt->execute();
        $stmt->close();
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[manage/auth] adminTokenMarkUsed failed: ' . $e->getMessage());
    }
}

/** 'unknown' (never recorded), 'fresh' or 'stale' — PURE (tested). */
function adminIdleDecision(int $lastActive, int $now, int $limit): string
{
    if ($lastActive <= 0) {
        return 'unknown';
    }
    return (($now - $lastActive) > $limit) ? 'stale' : 'fresh';
}

/* =========================================================================
 * AUTHENTICATION FUNCTIONS
 * ========================================================================= */

/**
 * Start the PHP session if not already active.
 */
function initSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => SESSION_LIFETIME,
            'path'     => '/manage/',
            /* Honour X-Forwarded-Proto as well as HTTPS (#1648 item 2).
               ELI5: if something in front of us handled the encryption, we
               still need to mark this cookie as HTTPS-only.
               Detail: behind a TLS-terminating proxy (a CDN, a load balancer)
               $_SERVER['HTTPS'] is unset on the origin even though the browser
               is on https — so this minted the /manage SESSION cookie WITHOUT
               `secure`, leaving it eligible to be sent over a plaintext
               request. includes/auth_cookie.php:61-63 already checks both for
               exactly this reason; the two cookie helpers in one codebase
               disagreeing was the actual defect. Latent on DreamHost today,
               which sets HTTPS directly — it becomes real the moment anything
               sits in front. */
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
            'httponly'  => true,
            'samesite'  => 'Strict',
        ]);
        /* #2395: PHP's default clean-up (about 24 minutes) wiped idle sessions long
           before the cookie or our own rule did. Ask for the same lifetime as the cookie. */
        @ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);
        session_name(SESSION_COOKIE);
        session_start();
        adminSessionEndIfRestored();
    }
}

/**
 * End an admin session that was signed in before the database was last restored. (#2375, D-201)
 *
 * ELI5: restoring a backup signs everybody out. Admin sessions live in PHP, not in the database, so
 * the restore leaves a new mark in the settings and a signed-in session without that mark is ended.
 *
 * Detail: the mark is put on the session now and again as the request ends, because a request may
 * empty and refill the session (a timed-out session brought back by its sign-in cookie does).
 * With no mark in the database (never restored) nothing happens. A database error leaves the
 * session alone and is tried again on the next request.
 *
 * @see appWeb/.sql/lib/restore-signout.php which writes the mark
 */
function adminSessionEndIfRestored(): void
{
    try {
        $key  = 'signed_out_by_restore';
        $stmt = getDbMysqli()->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        $mark = $row ? (string)$row[0] : '';
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        return;
    }
    if ($mark === '') {
        return;
    }
    if (isset($_SESSION['user_id']) && ($_SESSION['restore_mark'] ?? '') !== $mark) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['restore_mark'] = $mark;
    register_shutdown_function(static function () use ($mark): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['restore_mark'] = $mark;
        }
    });
}

/**
 * Check whether a user is currently logged in.
 *
 * If the PHP session has no user but the cross-subdomain `ihymns_auth`
 * cookie carries a valid API token (set by main-app sign-in via
 * `auth_login` / `auth_email_login_verify` / `auth_register`), promote
 * that token into the admin session so a user signed in on the main
 * app doesn't get bounced to /manage/login when they click Manage.
 * Without this, the two auth surfaces are independent — the main app
 * uses the Bearer/cookie token, /manage/ uses PHP $_SESSION — and a
 * curator/admin who's already signed in had to sign in twice. (#578)
 *
 * @return bool True if authenticated
 */
function isAuthenticated(): bool
{
    initSession();
    if (isset($_SESSION['user_id']) && isset($_SESSION['username'])) {
        return adminSessionTouch();
    }
    return adoptApiTokenSession();
}

/**
 * Count this request as activity, and apply the unused-too-long rule (#531, D-105, #2395).
 *
 * ELI5: every admin page the person opens counts as "still here". If they have
 * really been away longer than the limit, the browser session is dropped and we
 * try to sign them back in silently from their long sign-in cookie. Because it is
 * the same person, the hidden code in their open forms is kept, so those forms
 * still save; the session id is still changed (protection against session theft).
 *
 * Detail: lives in isAuthenticated() (not only requireAuth()) so pages that check
 * isAuthenticated() directly also count. We must NOT call logout() here — that
 * would end the 30-day sign-in too.
 *
 * @return bool true = still signed in; false = timed out and could not be re-adopted
 */
function adminSessionTouch(): bool
{
    $now        = time();
    $lastActive = (int)($_SESSION['last_activity'] ?? 0);
    $idle       = adminIdleDecision($lastActive, $now, adminIdleLimitSeconds());
    if ($idle !== 'stale') {
        /* S2 (security review, #2395): the session is only as good as the sign-in behind it. If that
           sign-in was ended (signed out in the public app or on another site, "sign out everywhere", a
           password change, an account switched off) or the cookie is gone or now belongs to someone else,
           drop the session. Whatever the cookie still legitimately says is then adopted below. */
        if (!adminSessionBacked($now)) {
            $endedUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
            $endedName   = (string)($_SESSION['username'] ?? '');
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            if (adoptApiTokenSession()) {
                /* Re-check finding 7: the cookie belongs to somebody else. Say so on the next page. */
                $newId = (int)($_SESSION['user_id'] ?? 0);
                if ($endedUserId > 0 && $newId !== $endedUserId) {
                    $_SESSION['admin_notice'] = 'You are now signed in as ' . (string)($_SESSION['username'] ?? '')
                        . ($endedName !== '' ? ' (the session for ' . $endedName . ' has ended).' : '.');
                }
                return true;
            }
            /* Re-check finding 8: write down WHY the session ended. */
            logActivity('auth.session_ended', 'user', (string)$endedUserId,
                ['reason' => 'sign_in_ended'], 'success', $endedUserId ?: null);
            $_SESSION['login_notice'] = 'You have been signed out. Please sign in again.';
            return false;
        }
        $_SESSION['last_activity'] = $now;
        return true;
    }

    $kickedUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $idleSeconds  = $now - $lastActive;
    $keepCsrf     = isset($_SESSION['csrf_token']) ? (string)$_SESSION['csrf_token'] : '';

    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    if (adoptApiTokenSession()) {
        $refreshedUserId = (int)($_SESSION['user_id'] ?? 0);
        /* Same person only: never hand one person's form code to another. */
        if ($keepCsrf !== '' && $kickedUserId !== null && $kickedUserId === $refreshedUserId) {
            $_SESSION['csrf_token'] = $keepCsrf;
        }
        logActivity(
            'auth.session_refresh',
            'user',
            (string)$refreshedUserId,
            ['idle_seconds' => $idleSeconds],
            'success',
            $refreshedUserId ?: null
        );
        $_SESSION['last_activity'] = $now;
        return true;
    }

    logActivity(
        'auth.session_timeout',
        'user',
        (string)($kickedUserId ?? ''),
        ['idle_seconds' => $idleSeconds],
        'success',
        $kickedUserId
    );
    $_SESSION['login_notice'] = 'Your session timed out. Please sign in again.';
    $_SESSION['login_stale_logged'] = true;   /* the sign-in page must not write the same event again */
    return false;
}

/**
 * Is this admin session still backed by a live sign-in? (S2, #2395, D-106)
 *
 * ELI5: the admin area is signed in because the long sign-in cookie says so. Once a minute we
 * ask the database "is that sign-in still alive, and is it still the same person?" If somebody
 * signed out (here, in the public app, or on another iHymns site), changed their password or
 * pressed "sign out everywhere", the answer is no and the admin session ends too.
 *
 * Detail: throttled to ADMIN_TOKEN_RECHECK_SECONDS so an ordinary page load costs nothing; a
 * successful check also stamps AdminLastUsedAt, which is what the "sign-in length" setting reads.
 * A database error leaves the session alone (and is retried on the next request) rather than
 * signing everyone out during an outage.
 *
 * @param int $now unix time (a parameter so tests need no clock tricks)
 */
function adminSessionBacked(int $now): bool
{
    /* Re-check finding 3: a password sign-in whose token row could not be saved has no sign-in to look up.
       It is trusted for a short, fixed time instead of being thrown out on the very next page. */
    if ($now < (int)($_SESSION['admin_password_only_until'] ?? 0)) {
        /* Review round 3, item 5: with no sign-in row to look up, the password itself is what is trusted. If it
           has changed since (a password change), or the account was switched off, the session ends. Checked at
           the same once-a-minute pace as the sign-in check.
           #2408 item 1: "sign out everywhere" (and every other path through apiTokenRevokeAllForUser()) writes a
           per-person "signed out everywhere" time; a session that began BEFORE it ends too. Signing out of one
           device or one site ends only that device's own sign-in, which this session does not have, so it is not
           affected. */
        if (($now - (int)($_SESSION['admin_token_checked'] ?? 0)) >= ADMIN_TOKEN_RECHECK_SECONDS) {
            $fp = (string)($_SESSION['admin_password_fp'] ?? '');
            try {
                $stmt = getDbMysqli()->prepare('SELECT `PasswordHash`, `IsActive` FROM `tblUsers` WHERE `Id` = ?');
                $uid  = (int)($_SESSION['user_id'] ?? 0);
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $u = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$u || (int)$u['IsActive'] !== 1 || $fp === '' || !hash_equals($fp, adminPasswordFingerprint((string)$u['PasswordHash']))) {
                    return false;
                }
                if (adminSignedOutEverywhereAt(getDbMysqli(), $uid) > (int)($_SESSION['admin_password_only_since'] ?? 0)) {
                    return false;
                }
                $_SESSION['admin_token_checked'] = $now;
            } catch (\Throwable $e) {
                if (songRelocateIsTransactionFatal($e)) { throw $e; }
                error_log('[manage/auth] password-only check could not run: ' . $e->getMessage());
            }
        }
        return true;
    }
    if (($now - (int)($_SESSION['admin_token_checked'] ?? 0)) < ADMIN_TOKEN_RECHECK_SECONDS) {
        return true;
    }
    $cookie = (string)($_COOKIE['ihymns_auth'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/i', $cookie)) {
        return false;
    }
    try {
        $db   = getDbMysqli();
        $user = adminUserFromAuthCookie($db, $cookie);
        if ($user === null || $user['id'] !== (int)($_SESSION['user_id'] ?? 0)) {
            return false;
        }
        $hash = hash('sha256', $cookie);
        $_SESSION['admin_token_checked'] = $now;
        adminTokenMarkUsed($db, $hash);
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[manage/auth] adminSessionBacked could not check: ' . $e->getMessage());
    }
    return true;
}

/**
 * When did this person last "sign out everywhere"? Unix seconds, 0 = never (or cannot be read). (#2408 item 1)
 *
 * ELI5: a short password-only admin session has no stored sign-in that "sign out everywhere" could end, so that
 * action leaves a note with the time instead (written by apiTokenRevokeAllForUser()); the session compares.
 *
 * @param \mysqli $db     open connection
 * @param int      $userId the person
 */
function adminSignedOutEverywhereAt(\mysqli $db, int $userId): int
{
    try {
        $key  = 'signed_out_everywhere_u' . $userId;
        $stmt = $db->prepare('SELECT SettingValue FROM tblAppSettings WHERE SettingKey = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $row ? (int)$row[0] : 0;
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        return 0;
    }
}

/**
 * Start the short password-only session bookkeeping (#2408 item 1: one place, used by both callers).
 */
function adminStartPasswordOnlySession(string $passwordHash): void
{
    $_SESSION['admin_password_only_until'] = time() + ADMIN_PASSWORD_ONLY_SECONDS;
    $_SESSION['admin_password_only_since'] = time();
    $_SESSION['admin_password_fp']         = adminPasswordFingerprint($passwordHash);
}

/**
 * Look up who a 30-day sign-in token belongs to, WITHOUT any PHP session (D-105, #2395).
 *
 * ELI5: the maintenance page needs to know "is this a global admin?". The answer is in
 * the long sign-in cookie. Reading it must not start (or wipe) the admin browser session.
 *
 * @param \mysqli $db    open connection
 * @param string  $token the raw 64-hex cookie value
 * @return array{id:int,role:string}|null null for malformed, unknown, expired, deactivated,
 *                                        or an account waiting for deletion
 */
function adminUserFromAuthCookie(\mysqli $db, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return null;
    }
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
    $notWaiting = accountDeletionColumnsReady($db) ? ' AND u.DeletionDueAt IS NULL' : '';
    $hash = hash('sha256', $token);
    $now  = gmdate('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'SELECT u.Id AS id, u.Role AS role
           FROM tblApiTokens t JOIN tblUsers u ON u.Id = t.UserId
          WHERE t.Token = ? AND t.ExpiresAt > ? AND u.IsActive = 1' . $notWaiting . ' LIMIT 1'
    );
    $stmt->bind_param('ss', $hash, $now);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? ['id' => (int)$row['id'], 'role' => (string)$row['role']] : null;
}

/**
 * If the request carries a valid `ihymns_auth` cookie (the API token
 * issued by the main-app sign-in flow), look it up in tblApiTokens and
 * seed $_SESSION as if the user had signed in via /manage/login. The
 * token must be unexpired and the user active. Sliding-expiry behaviour
 * mirrors the main API (`getAuthenticatedUser` in api.php) so the same
 * user being active on /manage/ keeps the token alive.
 *
 * Returns true on success (session now populated), false otherwise.
 */
function adoptApiTokenSession(): bool
{
    /* Cookie name + shape must match api.php. The cookie is httponly so
       JS can't read it but the request carries it for us. */
    if (empty($_COOKIE['ihymns_auth'])) {
        return false;
    }
    $token = (string)$_COOKIE['ihymns_auth'];
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return false;
    }

    try {
        $db          = getDbMysqli();
        $hashedToken = hash('sha256', $token);
        $now         = gmdate('Y-m-d H:i:s');
        /* S1 (security review, #2395): when the "last used for admin" column exists, read it (and the
           creation time as the fallback) so a sign-in unused for longer than the limit is NOT adopted. */
        $hasLast     = adminTokenColumnReady($db);
        $lastCols    = $hasLast ? ', t.AdminLastUsedAt AS admin_last, UNIX_TIMESTAMP(t.CreatedAt) AS created_ts' : '';
        $stmt        = $db->prepare(
            'SELECT u.Id        AS id,
                    u.Username  AS username,
                    t.ExpiresAt AS expires_at' . $lastCols . '
               FROM tblApiTokens t
               JOIN tblUsers     u ON u.Id = t.UserId
              WHERE t.Token     = ?
                AND t.ExpiresAt > ?
                AND u.IsActive  = 1'
        );
        $stmt->bind_param('ss', $hashedToken, $now);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        /* D-105: the unused-too-long limit, read with the same connection. */
        $idleRaw = $row ? adminIdleSettingRaw($db) : null;
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        error_log('[manage/auth] adoptApiTokenSession failed: ' . $e->getMessage());
        return false;
    }

    if (!$row) {
        return false;
    }

    /* S1: the unused-too-long rule, decided from the DATABASE (it outlives the PHP session). Last use =
       the admin last-used time, else when the sign-in was created. Too old → the password is needed. */
    if (array_key_exists('admin_last', $row)) {
        $lastTs = !empty($row['admin_last']) ? (int)strtotime($row['admin_last'] . ' UTC') : (int)($row['created_ts'] ?? 0);
        if (adminIdleDecision($lastTs, time(), adminIdleLimitFromSetting($idleRaw ?? null)) === 'stale') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['login_notice'] = 'You have not used the admin area for a while. Please sign in again.';
                /* Re-check finding 2: remember that a REAL sign-in was refused, so the sign-in page can offer
                   a way out to someone who has no password (an account made by signing in with Apple). */
                $_SESSION['login_stale_cookie'] = (int)$row['id'];
            }
            return false;
        }
    }

    /* SECURITY (#1906) — session-fixation defence on the cross-surface promotion.
       An anonymous /manage PHP session is about to become an AUTHENTICATED one
       purely on the strength of the cross-subdomain ihymns_auth cookie, so rotate
       the session id BEFORE seeding the identity — a PHPSESSID fixed on the victim
       before promotion must not survive into the now-authenticated session. Every
       OTHER identity-seeding path in this file already does this (the login POST
       handler + the idle-refresh paths); adoptApiTokenSession() was the one that
       didn't. Fires once per promotion (isAuthenticated() short-circuits after),
       not per request. Guarded on an active session. */
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    /* Promote the token into $_SESSION exactly as /manage/login.php's
       successful POST handler would. The rest of the admin surface
       reads $_SESSION['user_id'] / ['username'] and never touches the
       cookie directly, so this keeps the call sites unchanged. */
    /* Re-check finding 5: the sign-in page's form code was made for nobody (".0"); drop it so the next form
       code names this person. A caller that knows it is the same person puts its own code back. */
    unset($_SESSION['csrf_token'], $_SESSION['login_stale_cookie'], $_SESSION['admin_password_only_until'], $_SESSION['admin_password_only_since']);
    $_SESSION['user_id']       = (int)$row['id'];
    $_SESSION['username']      = (string)$row['username'];
    $_SESSION['last_activity'] = time();
    $_SESSION['admin_idle_limit'] = adminIdleLimitFromSetting($idleRaw ?? null);
    $_SESSION['admin_token_checked'] = time();
    adminTokenMarkUsed($db, $hashedToken);

    /* Slide the token expiry (#390) so an active manage-side user keeps their main-app sign-in alive too. */
    adminSlideSignInExpiry($db, $token, (string)($row['expires_at'] ?? ''));

    return true;
}

/**
 * Renew a LIVE sign-in's 30 days, and its browser cookie with it (#390, #2395; shared by two callers, #2408 item 2).
 *
 * ELI5: using the admin area keeps the person's sign-in alive, in the database AND in the browser.
 *
 * Detail: written to once a day at most (only when the new end is at least a day later than the old one). Security
 * review finding 2: only a sign-in that is STILL live may be renewed. Without `ExpiresAt > now`, a renewal already
 * under way when the person signed out (a sign-out sets the expiry to a second ago) would write a fresh 30 days
 * over the ended row and bring it back to life; the check is part of the same UPDATE, so there is no gap. The
 * cookie moves only when the row did, to the same new expiry as the main API's slideAuthTokenExpiry().
 * Never throws (a failure is logged and the sign-in simply is not renewed this time).
 *
 * @param \mysqli $db        open connection
 * @param string  $token     the raw 64-hex cookie value
 * @param string  $expiresAt the row's current ExpiresAt (UTC text)
 */
function adminSlideSignInExpiry(\mysqli $db, string $token, string $expiresAt): void
{
    try {
        if ($expiresAt === '') {
            return;
        }
        $capTs    = strtotime($expiresAt . ' UTC');
        $nowTs    = time();
        $newCapTs = $nowTs + 30 * 86400;
        if (!$capTs || ($newCapTs - $capTs) < 86400) {
            return;
        }
        $hashedToken = hash('sha256', $token);
        $stmt = $db->prepare(
            'UPDATE tblApiTokens SET ExpiresAt = ? WHERE Token = ? AND ExpiresAt < ? AND ExpiresAt > ?'
        );
        $newCap = gmdate('Y-m-d H:i:s', $newCapTs);
        $nowStr = gmdate('Y-m-d H:i:s', $nowTs);
        $stmt->bind_param('ssss', $newCap, $hashedToken, $newCap, $nowStr);
        $stmt->execute();
        $renewed = $stmt->affected_rows > 0;
        $stmt->close();
        if ($renewed) {
            setAuthTokenCookie($token, $newCapTs);
        }
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        error_log('[manage/auth] sliding-expiry failed: ' . $e->getMessage());
    }
}

/**
 * Get the currently authenticated user, or null.
 *
 * @return array|null User row from database, or null if not logged in
 */
function getCurrentUser(): ?array
{
    if (!isAuthenticated()) {
        return null;
    }

    $db = getDbMysqli();
    /* Aliased to lowercase keys so the rest of /manage/ (index.php,
       users.php, entitlements.php, admin-nav.php, …) can use the
       $currentUser['role'] / ['username'] / ['display_name'] shape
       consistently. Passing a null key to the typed hasRole()
       parameter previously fatal-errored the admin dashboard mid-
       render. */
    /* AvatarService (#616) is included via COALESCE-on-COLUMN_EXISTS
       so the admin nav still renders on a partly-migrated install
       that hasn't yet applied migrate-user-avatar-service. NULL value
       means "inherit project default" — admin-nav.php passes it
       straight to userAvatarUrl()'s third arg, which treats NULL as
       "use APP_CONFIG default". */
    $hasAvatarService = false;
    $colCheck = $db->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblUsers'
            AND COLUMN_NAME  = 'AvatarService' LIMIT 1"
    );
    if ($colCheck && $colCheck->fetch_row() !== null) { $hasAvatarService = true; }
    if ($colCheck) { $colCheck->close(); }

    $avatarSvcCol = $hasAvatarService ? ', AvatarService AS avatar_service' : ', NULL AS avatar_service';

    /* #2300 W10: while a 30-day deletion is waiting, an old browser session counts for nothing. Only a real
       sign-in (which cancels the deletion first) gets back in. Column-gated: before the accounts migration the
       column is not there. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
    $notWaiting = accountDeletionColumnsReady($db) ? ' AND DeletionDueAt IS NULL' : '';
    $stmt = $db->prepare(
        "SELECT Id AS id,
                Username AS username,
                DisplayName AS display_name,
                Role AS role,
                Email AS email
                {$avatarSvcCol}
         FROM tblUsers
         WHERE Id = ? AND IsActive = 1{$notWaiting}"
    );
    $userId = (int)$_SESSION['user_id'];
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Require authentication — redirect to login page if not logged in.
 * Call this at the top of any protected page.
 */
function requireAuth(): void
{
    /* If no users exist yet, redirect to setup */
    if (needsSetup()) {
        header('Location: /manage/setup');
        exit;
    }

    if (!isAuthenticated()) {
        adminSignedOutResponse(true);
    }

    /* The unused-too-long rule (#531, D-105) now runs inside isAuthenticated()
       above, so every admin page counts, not only pages that call requireAuth(). */

    /* Verify the user still exists and is active */
    $user = getCurrentUser();
    if ($user === null) {
        /* Switched off, or waiting for deletion (small item 8, #2395): end the session, then answer a
           script with the same 401 a signed-out script gets, never a redirect it would mistake for success. */
        logout();
        adminSignedOutResponse(false);
    }
}

/**
 * 'json' or 'redirect': how to answer a request that is not signed in — PURE (tested).
 *
 * ELI5: a script that is saving something needs a plain "401, you are signed out" it can read; a person who
 * clicked a link needs the sign-in page.
 *
 * Detail (#2395, review small item 7 and re-check finding 1): a page navigation (Sec-Fetch-Mode: navigate) is
 * always a redirect. Any other fetch mode is JSON even without X-Requested-With. With no fetch-mode header at all
 * (an old browser) JSON is used only when X-Requested-With is XMLHttpRequest (the value every admin script sends).
 *
 * @param array<string,mixed> $server $_SERVER or a test copy
 */
function adminSignedOutDecision(array $server): string
{
    $mode = strtolower((string)($server['HTTP_SEC_FETCH_MODE'] ?? ''));
    if ($mode === 'navigate' || $mode === 'nested-navigate') {
        return 'redirect';
    }
    /* Re-check finding 1 (#2395, D-106): a background request (any fetch mode other than a page load) is
       answered with JSON even when the script forgot X-Requested-With, so it can never be sent to the
       sign-in page as if it were a person. */
    if ($mode !== '') {
        return 'json';
    }
    return strtolower((string)($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest' ? 'json' : 'redirect';
}

/**
 * Should the sign-in page write the "sign-in refused: unused too long" activity row now? (#2408 item 3)
 *
 * ELI5: one time-out must leave ONE row. The idle check may already have written it; the sign-in page writes it
 * only when nobody has, and only once per person until they sign in again.
 *
 * Detail: PURE apart from the session array it is given (so a test can pass a copy). Marks the person as logged
 * whether it logs or finds the idle check already did, so a refresh of the sign-in page adds nothing.
 *
 * @param array<string,mixed> $session $_SESSION or a test copy (changed)
 */
function adminStaleLoginShouldLog(array &$session, int $staleUserId): bool
{
    if ($staleUserId <= 0) {
        return false;
    }
    $already = !empty($session['login_stale_logged']) || (int)($session['login_stale_logged_uid'] ?? 0) === $staleUserId;
    unset($session['login_stale_logged']);
    $session['login_stale_logged_uid'] = $staleUserId;
    return !$already;
}

/**
 * Should "where the person was going" be remembered for after sign-in? PURE (tested).
 *
 * ELI5: only a real page load is worth coming back to. A search box quietly asking for results in the
 * background must not replace the page the person actually asked for.
 *
 * Detail (re-check finding 1, #2395): remember only a GET page load: no X-Requested-With, the browser says
 * "navigate" (or says nothing at all, an old browser), and no `?action=` lookup in the address.
 *
 * @param array<string,mixed> $server $_SERVER or a test copy
 * @param array<string,mixed> $get    $_GET or a test copy
 */
function adminRememberPageDecision(array $server, array $get): bool
{
    return adminRememberPageTarget($server, $get) !== null;
}

/**
 * The address to come back to after sign-in, or null for "do not remember" — PURE (tested; review round 3, item 9).
 *
 * ELI5: a page load is worth coming back to. For a form that was posted, come back to the form's page (not
 * the posted address, which cannot be re-sent), so a saved draft can be offered there.
 *
 * Detail: background requests (X-Requested-With, or any fetch mode other than navigate) are never remembered. A
 * GET page link carrying `?action=` is remembered by PATH only, and only when the browser says "navigate" (with no
 * fetch header it is taken for a lookup). A POST is remembered only on "navigate" too (#2408 item 10), keeping its
 * query string unless that carries `?action=`. A plain GET keeps its whole address.
 *
 * @param array<string,mixed> $server $_SERVER or a test copy
 * @param array<string,mixed> $get    $_GET or a test copy
 */
function adminRememberPageTarget(array $server, array $get): ?string
{
    $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        return null;
    }
    if (strtolower((string)($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        return null;
    }
    $mode = strtolower((string)($server['HTTP_SEC_FETCH_MODE'] ?? ''));
    if ($mode !== '' && $mode !== 'navigate') {
        return null;
    }
    $uri  = (string)($server['REQUEST_URI'] ?? '/manage/');
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?? '/manage/');
    /* #2408 item 10: a POST is remembered only when the browser SAYS it is a page navigation (an old browser that
       sends no fetch header might be sending a background POST), the same rule a `?action=` GET already had. */
    if ($method === 'POST') {
        if ($mode !== 'navigate') {
            return null;
        }
        /* The form's page comes back WITH its ordinary query string (a record id, a filter), but never a
           `?action=` one: that is a command, not a page. */
        $query = (string)(parse_url($uri, PHP_URL_QUERY) ?? '');
        return ($query !== '' && !isset($get['action'])) ? $path . '?' . $query : $path;
    }
    if (isset($get['action'])) {
        return $mode === 'navigate' ? $path : null;
    }
    return $uri;
}

/**
 * Answer a request that is not (or no longer) signed in, then stop (#2395).
 *
 * @param bool $rememberPage true = after sign-in, come back to this page (normal pages)
 */
function adminSignedOutResponse(bool $rememberPage): never
{
    if (adminSignedOutDecision($_SERVER) === 'json') {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'error' => 'You have been signed out.', 'reason' => 'signed_out']);
        exit;
    }
    $target = $rememberPage ? adminRememberPageTarget($_SERVER, $_GET) : null;
    if ($target !== null) {
        /* Store the requested page so we can redirect back after login (a posted form returns to its page) */
        initSession();
        $_SESSION['redirect_after_login'] = $target;
    }
    header('Location: /manage/login');
    exit;
}

/**
 * The ONE gate for an admin page: stop with the right answer unless someone is signed in (#2395).
 * Replaces the three-line "if not signed in, redirect to login" that ~40 pages each carried.
 */
function adminRequireSignedIn(): void
{
    if (!isAuthenticated()) {
        adminSignedOutResponse(true);
    }
}

/* =========================================================================
 * ROLE HIERARCHY
 *
 * Levels (highest to lowest):
 *   global_admin — Auto-assigned to first registered user; full powers
 *   admin        — Can manage users (assign roles up to 'admin')
 *   editor       — Curator/editor: can edit songs via /manage/editor/
 *   user         — Public user: can sync setlists across devices
 *
 * Each role inherits the capabilities of all roles below it.
 * ========================================================================= */

/** @var array<string,int> Role name → numeric level (higher = more privileged) */
const ROLE_LEVELS = [
    'user'         => 1,
    'editor'       => 2,
    'admin'        => 3,
    'global_admin' => 4,
];

/**
 * All valid role names in display order (lowest to highest).
 * @return string[]
 */
function allRoles(): array
{
    return ['user', 'editor', 'admin', 'global_admin'];
}

/**
 * Get the numeric privilege level for a role.
 *
 * @param string $role Role name
 * @return int Level (0 if unknown)
 */
function roleLevel(string $role): int
{
    return ROLE_LEVELS[$role] ?? 0;
}

/**
 * Human-readable label for a role.
 *
 * @param string $role Role name
 * @return string Display label
 */
function roleLabel(string $role): string
{
    return match ($role) {
        'global_admin' => 'Global Admin',
        'admin'        => 'Admin',
        'editor'       => 'Curator / Editor',
        'user'         => 'User',
        default        => ucfirst($role),
    };
}

/**
 * Check whether a user's role meets or exceeds a minimum required role.
 *
 * @param string $userRole    The user's actual role
 * @param string $requiredRole The minimum role needed
 * @return bool
 */
function hasRole(string $userRole, string $requiredRole): bool
{
    return roleLevel($userRole) >= roleLevel($requiredRole);
}

/**
 * Require admin role (admin or global_admin) — returns 403 otherwise.
 */
function requireAdmin(): void
{
    requireAuth();
    $user = getCurrentUser();
    if ($user === null || !hasRole($user['role'], 'admin')) {
        adminDenyRole('admin');
    }
}

/**
 * Require editor role (editor, admin, or global_admin) — returns 403 otherwise.
 */
function requireEditor(): void
{
    requireAuth();
    $user = getCurrentUser();
    if ($user === null || !hasRole($user['role'], 'editor')) {
        adminDenyRole('editor');
    }
}

/**
 * Require global admin — returns 403 for all other roles.
 */
function requireGlobalAdmin(): void
{
    requireAuth();
    $user = getCurrentUser();
    if ($user === null || $user['role'] !== 'global_admin') {
        adminDenyRole('global_admin');
    }
}

/**
 * Attempt to log in with the given credentials.
 *
 * @param string $username The username
 * @param string $password The plaintext password
 * @return array|null The user row on success, null on failure
 */
function attemptLogin(string $username, string $password): ?array
{
    $normalised = strtolower(trim($username));
    $db = getDbMysqli();

    /* SECURITY (brute-force — #1386 audit): the /manage admin login (the
       highest-value accounts: admin / global_admin) was previously unthrottled,
       unlike the public api.php auth_login. Mirror that IP lockout — reject
       after 10 failed attempts from this IP in 15 minutes BEFORE verifying the
       password, so the lockout holds even for a correct guess during the window.
       REMOTE_ADDR (not a spoofable forwarded header) is the rate-limit key. */
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($clientIp !== '') {
        /* #1929 — action-scoped via the ONE shared helper (includes/rate_limit.php)
           so an unrelated action writing into the same generic tblLoginAttempts
           table can no longer inflate THIS lockout. De-duplicates what used to be
           a byte-for-byte copy of this same query in api.php's auth_login case. */
        $recentFailures = authLoginIpFailureCount($clientIp);
        if ($recentFailures >= IHYMNS_AUTH_IP_MAX) {
            logActivity('auth.login', 'user', $normalised,
                ['reason' => 'rate_limited', 'recent_failures' => $recentFailures], 'failure');
            return null;
        }
    }

    /* SECURITY (#1027 — the /manage half) — per-ACCOUNT lockout, sharing the
       SAME action name + SAME key derivation as api.php's auth_login. The
       per-IP block above only stops ONE address; this bucket counts bad
       guesses aimed at one account from ANY address, so a botnet giving each
       node fewer than 10 tries can no longer grind an admin password forever
       through /manage — the surface #1386's own comment calls "the
       highest-value accounts: admin / global_admin". Because it is the SAME
       'auth_login_acct' bucket the public API fills, an attacker splitting
       guesses across /api and /manage draws down ONE 20/15-min allowance, not
       two. Checked BEFORE the user fetch + password_verify() so a hammered
       account is refused without spending a bcrypt. FAIL-OPEN via the shared
       limiter (a counter-table blip degrades to today's behaviour, never a
       Sunday-morning lockout). Uses $username (the raw submission) not
       $normalised: the fold lives inside authLoginAcctKey() so both surfaces
       bucket identically (see includes/rate_limit.php). */
    $acctKey = authLoginAcctKey($username);
    if (!checkRateLimit(IHYMNS_AUTH_ACCT_ACTION, $acctKey, IHYMNS_AUTH_ACCT_MAX, IHYMNS_AUTH_ACCT_WINDOW, false)) {
        logActivity('auth.login', 'user', $normalised,
            ['reason' => 'rate_limited_account'], 'failure');
        return null;   /* caller shows the same generic invalid-credentials error */
    }

    $stmt = $db->prepare('SELECT * FROM tblUsers WHERE Username = ? AND IsActive = 1');
    $stmt->bind_param('s', $normalised);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user || !password_verify($password, $user['PasswordHash'])) {
        /* SECURITY: record the failed attempt in tblLoginAttempts so the
           brute-force counter above can see it (mirrors api.php auth_login).
           #1929 — Action='login' via the shared primitive
           (includes/rate_limit.php). */
        if ($clientIp !== '') {
            loginAttemptsInsert($db, $clientIp, $normalised, false, 'login');
        }
        /* #1027 — the SAME failure also fills the per-account bucket checked at
           the top of this function, written through the shared helper so the
           read and the write stay one pair (includes/rate_limit.php). This
           line sits INSIDE the shared "unknown user OR wrong password" branch,
           so the counter advances identically for a real and an imaginary
           account — keeping the lockout from becoming a username-existence
           oracle, exactly as api.php's auth_login does. */
        recordRateLimitHit(IHYMNS_AUTH_ACCT_ACTION, $acctKey, false);
        /* Failed login (#535) — record reason without leaking whether
           the username existed (the `reason` distinguishes "no such
           user" from "wrong password" only at the row level, never
           in the user-facing response). */
        logActivity(
            'auth.login',
            'user',
            $normalised,
            [
                'reason'   => $user ? 'wrong_password' : 'unknown_user',
                'username' => mb_substr($normalised, 0, 100),
            ],
            'failure',
            $user ? (int)$user['Id'] : null
        );
        return null;
    }

    /* #2300 W10: a correct sign-in cancels a waiting 30-day deletion. It is done HERE, directly, because the
       cross-site sign-in step below hides its own failures, so nothing there could be relied on. If the
       cancel itself fails the sign-in is refused (nothing was changed), so a person is never signed in with
       a deletion still waiting behind their back. */
    try {
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
        if (accountDeletionCancel($db, (int)$user['Id'], 'manage_sign_in', true)) {
            accountDeletionCancelledMemory((int)$user['Id'], true);
        }
    } catch (\Throwable $e) {
        error_log('[manage/auth] attemptLogin could not cancel a waiting deletion: ' . $e->getMessage());
        return null;
    }

    /* Re-check finding 9, as changed by round 3 R1: the browser may still carry an older sign-in cookie. If it is
       this person's own LIVE sign-in it is KEPT and renewed (see adminReuseOwnLiveSignIn() below), not ended; it is
       read now because minting a new one overwrites it. */
    $oldCookie = (string)($_COOKIE['ihymns_auth'] ?? '');

    /* Set session */
    initSession();
    session_regenerate_id(true);
    $_SESSION['user_id']  = (int)$user['Id'];
    $_SESSION['username'] = $user['Username'];
    /* Small item 1 (#2395): a password sign-in starts the same bookkeeping an adopted one does, so
       the unused-too-long rule and the sign-in check work from the very first page. */
    $_SESSION['last_activity']    = time();
    $_SESSION['admin_idle_limit'] = adminIdleLimitFromSetting(adminIdleSettingRaw($db));
    /* The sign-in page's form code was made for nobody (".0"); drop it so the next form code names this person. */
    unset($_SESSION['csrf_token']);

    /* Cross-surface sign-in (#1377/#1376) — ALSO mint an `ihymns_auth` API
       token + cookie so this admin is recognised as logged-in on the PUBLIC
       app, not just inside the path-scoped /manage area. A mint failure does
       not block the login (it is wrapped + logged, never thrown), but it is
       NOT free: the admin session is checked against its stored sign-in once a
       minute, so a session with none gets a short fixed life instead
       (ADMIN_PASSWORD_ONLY_SECONDS, below). The matching
       revocation happens in logout() below, which already DELETEs the token
       row + clears the cookie — so login/logout are symmetric. */
    /* Review round 3, R1: when the browser's cookie is THIS person's own live sign-in, it is the very one the
       public app keeps and sends as its Bearer token. Ending it signed the app out the moment the person typed
       their password here. So it is KEPT (and stamped as used in the admin area); nothing new is made. */
    $mintedHash = adminReuseOwnLiveSignIn($db, (int)$user['Id'], $oldCookie);
    if ($mintedHash === '') {
        $mintedHash = mintCrossSurfaceAuthToken((int)$user['Id']);
    }
    if ($mintedHash !== '') {
        $_SESSION['admin_token_checked'] = time();
        unset($_SESSION['admin_password_only_until'], $_SESSION['admin_password_only_since'], $_SESSION['admin_password_fp'], $_SESSION['login_stale_logged_uid']);
    } else {
        unset($_SESSION['login_stale_logged_uid']);
        /* Re-check finding 3: the password was right but the new sign-in could not be saved. Without a stored
           sign-in the "is it still alive?" check would sign the person out on the very next page, every time.
           Trust the password for a short fixed time instead (the check applies again after that). The
           password's fingerprint and start time are kept so a password change or "sign out everywhere" still ends it. */
        adminStartPasswordOnlySession((string)$user['PasswordHash']);
        $_SESSION['admin_token_checked']       = time();
    }

    /* Successful login (#535). */
    logActivity(
        'auth.login',
        'user',
        (string)$user['Id'],
        $mintedHash === '' ? ['username' => $user['Username'], 'reason' => 'password_only_no_token'] : ['username' => $user['Username']],
        'success',
        (int)$user['Id']
    );

    return $user;
}

/**
 * If the browser's `ihymns_auth` cookie is this person's own LIVE sign-in, keep it and stamp it (R1, round 3).
 *
 * ELI5: the browser and the public app share ONE sign-in. Typing the password at /manage proves who you are;
 * it must not tear up the sign-in the app is using.
 *
 * Accepted trade-off (D-119, #2408 item 4): a stolen copy of this same cookie shares the sign-in, so it also counts
 * as recently used here. The sign-in is one record and cannot tell two holders apart; the alternative (a new
 * sign-in on every password entry) would sign the public app out. "Sign out everywhere" ends a stolen copy.
 *
 * @return string sha256 of the kept sign-in, or '' when there is none to keep
 */
function adminReuseOwnLiveSignIn(\mysqli $db, int $userId, string $cookie): string
{
    if (preg_match('/^[a-f0-9]{64}$/i', $cookie) !== 1) {
        return '';
    }
    try {
        $owner = adminUserFromAuthCookie($db, $cookie);
        if ($owner === null || $owner['id'] !== $userId) {
            return '';
        }
        $hash = hash('sha256', $cookie);
        adminTokenMarkUsed($db, $hash);
        /* #2408 item 2: typing the password renews the reused sign-in's 30 days (row and cookie together, only if
           it is still live), exactly as adopting it does, so someone with minutes left is not signed out right
           after proving who they are. */
        $stmt = $db->prepare('SELECT ExpiresAt FROM tblApiTokens WHERE Token = ?');
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $exp = $stmt->get_result()->fetch_row();
        $stmt->close();
        adminSlideSignInExpiry($db, $cookie, $exp ? (string)$exp[0] : '');
        return $hash;
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[manage/auth] adminReuseOwnLiveSignIn failed: ' . $e->getMessage());
        return '';
    }
}

/** A short fingerprint of a password hash, kept in the session during the password-only window (item 5). */
function adminPasswordFingerprint(string $passwordHash): string
{
    return hash('sha256', 'admin-pw-fp|' . $passwordHash);
}

/**
 * Mint a cross-subdomain `ihymns_auth` API token for a just-authenticated
 * /manage user and set the matching cookie, so the PUBLIC app recognises
 * them as signed-in (full access + the maintenance bypass in
 * includes/maintenance.php). (#1377/#1376)
 *
 * STORAGE SHAPE — must match api.php EXACTLY or getCurrentUser() / the public
 * api.php would never resolve the token:
 *   - raw token  = bin2hex(random_bytes(32))  → 64-char hex (api.php line ~2141)
 *   - tblApiTokens.Token stores hash('sha256', rawToken)  (api.php line ~2144-2146)
 *   - the COOKIE carries the RAW token; lookups re-hash it (adoptApiTokenSession()
 *     above + getAuthenticatedUser() in api.php both compute hash('sha256', cookie)).
 *
 * EXPIRY — 30 days, matching the main-app login (api.php auth_login/auth_register
 * both use `time() + 30 * 86400`). The admin area's own "unused for too long"
 * rule is the D-105 setting (default 30 days, see adminIdleLimitFromSetting()
 * and tblApiTokens.AdminLastUsedAt); this token is the longer-lived "is this
 * user signed in across subdomains" record, exactly as a main-app sign-in would create. Picking
 * the SAME 30 days keeps a /manage sign-in indistinguishable from a public-app
 * sign-in (and lets the existing sliding-expiry logic treat them identically).
 *
 * Failure: ANY failure is logged and swallowed and '' is returned (never thrown). The caller
 * (attemptLogin) then gives the session a short password-only life, because without a stored
 * sign-in the admin session's own once-a-minute check would end it on the next page.
 * All SQL is bound (rule #5).
 *
 * @param int $userId The just-authenticated user's id (already validated).
 * @return string sha256 hash of the new sign-in, or '' if it could not be made.
 */
function mintCrossSurfaceAuthToken(int $userId): string
{
    try {
        $db = getDbMysqli();

        /* Same generation as api.php: 32 random bytes → 64 hex chars. The
           RAW token goes in the cookie; the DB stores only its sha256 hash so
           a DB dump can't be replayed as a live bearer token. */
        /* C3 (epic #2180): through the ONE token maker (30 days, see docblock).
           #1975 no-device-meta: internal admin↔public cross-surface BRIDGE token,
           not a user sign-in — the user's real sign-in already produced a named
           device row, and naming this internal token would list a confusing
           duplicate. Deliberately carries no device metadata (`null`; guarded by
           tests/php/test-api-token-device-meta.php's mint-coverage check). */
        $rawToken = apiTokenMint($db, $userId, null, 'cross_surface', $expiresAtTs);

        /* Set the cross-subdomain cookie with the RAW token + the shared cookie
           options (domain `.ihymns.app`, path `/`, HttpOnly, SameSite=Lax,
           Secure-on-HTTPS) so the public app's getAuthenticatedUser() picks it
           up. Helper comes from includes/auth_cookie.php (required at top). */
        if (function_exists('setAuthTokenCookie')) {
            setAuthTokenCookie($rawToken, $expiresAtTs);
            if (!headers_sent()) {
                $_COOKIE['ihymns_auth'] = $rawToken;   /* this request now sees what the browser will send next */
            }
        }
        /* S1/S2: the sign-in has just opened the admin area; remember that, and hand its hash back. */
        $mintedHash = hash('sha256', $rawToken);
        adminTokenMarkUsed($db, $mintedHash);
        return $mintedHash;
    } catch (\Throwable $e) {
        /* Not thrown: the caller falls back to a short password-only session (see the
           docblock), so a mint failure costs the public-app sign-in, not the admin login. */
        error_log('[manage/auth] mintCrossSurfaceAuthToken failed: ' . $e->getMessage());
    }
    return '';
}

/**
 * Log out the current user and destroy the session.
 *
 * Also revokes the cross-subdomain `ihymns_auth` API token so the
 * main app gets signed out at the same time (#764) — only call this
 * for an explicit user-initiated logout. The unused-too-long path in
 * adminSessionTouch() deliberately does NOT call logout(): it wipes the
 * /manage/ session but preserves the API token so a silent sign-back-in
 * can carry the same user back in (while the sign-in is within the
 * D-105 limit; past it, a password is needed).
 *
 * This is the REVOKE half of the cross-surface sign-in introduced in
 * #1377/#1376 (attemptLogin() now MINTs an `ihymns_auth` token on every
 * successful /manage login). Because login mints and logout revokes, an
 * admin who signs out of /manage is also signed out of the public app —
 * the two surfaces stay symmetric. The DELETE below already matched the
 * minted shape (sha256 hash of the raw cookie), so no change was needed
 * there; the cookie clear now reuses the shared clearAuthTokenCookie()
 * helper so its attributes are byte-identical to the set-side.
 *
 * @param bool $logEvent Set false when the caller is already writing
 *                       a more-specific row, to avoid double-logging.
 */
function logout(bool $logEvent = true): void
{
    initSession();

    /* Capture the user id BEFORE we wipe the session — otherwise the
       log row gets attributed to NULL and we lose the "who logged out"
       information. (#535) */
    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    if ($logEvent && $userId !== null && $userId > 0) {
        logActivity('auth.logout', 'user', (string)$userId, [], 'success', $userId);
    }

    /* Also invalidate any `ihymns_auth` API-token cookie that the
       main-site sign-in flow set (#764). Without this, the
       isAuthenticated() fallback in this same file calls
       adoptApiTokenSession(), which reads the still-valid cookie,
       looks up tblApiTokens, and re-seeds $_SESSION — so /manage/login
       would adopt the token immediately after logout() destroys the
       session and bounce the user straight back to /manage/.

       Three things have to happen:
         1. DELETE the row in tblApiTokens (otherwise the cookie value
            keeps working on a future request that re-presents it).
         2. Clear the cookie so the browser doesn't keep sending it.
         3. Be tolerant: a missing tblApiTokens table or DB outage
            must not block the rest of the logout. */
    $tokenCookie = (string)($_COOKIE['ihymns_auth'] ?? '');
    if ($tokenCookie !== '' && preg_match('/^[a-f0-9]{64}$/i', $tokenCookie)) {
        try {
            if (function_exists('getDbMysqli')) {
                $db = getDbMysqli();
                $stmt = $db->prepare('DELETE FROM tblApiTokens WHERE Token = ?');
                if ($stmt) {
                    $tokenHash = hash('sha256', $tokenCookie);
                    $stmt->bind_param('s', $tokenHash);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        } catch (\Throwable $e) {
            error_log('[manage logout] tblApiTokens delete failed: ' . $e->getMessage());
        }
    }
    if (!empty($_COOKIE['ihymns_auth']) && !headers_sent()) {
        /* Clear via the SHARED helper (#1377/#1376) so the expiry cookie
           carries the EXACT same path/domain/secure/HttpOnly/SameSite
           attributes as the set-side (setAuthTokenCookie()). The previous
           inline version scoped the clear to the bare host (`$host`) rather
           than the `.ihymns.app` parent domain the cookie was actually set
           with — a domain mismatch can leave the parent-domain cookie behind
           in some browsers, so an admin who "logged out" could still be seen
           as signed-in on a sibling subdomain. clearAuthTokenCookie() mirrors
           _authCookieOpts() exactly, eliminating that drift. */
        if (function_exists('clearAuthTokenCookie')) {
            clearAuthTokenCookie();
        }
        unset($_COOKIE['ihymns_auth']);
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }

    session_destroy();
}

/**
 * Is this a first install, with no administrator yet?
 *
 * ELI5: the setup pages work without signing in, so they open only when we are
 * sure nobody has an account here. "I could not find out" is not "nobody".
 *
 * Yes means one of:
 *   - no database has been configured yet (there is no credentials file), or
 *   - the database answers and the users table is missing or empty, and no
 *     restore is part way through (restore.php empties that table for a while).
 * Anything else that goes wrong ends the request with a 503 and a general
 * message, so callers only ever get a definite answer.
 *
 * @see appWeb/.sql/lib/restore-marker.php  marks a restore that is not finished
 */
function needsSetup(): bool
{
    $credentials = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!defined('DB_HOST') && !file_exists($credentials)) {
        return true;
    }

    try {
        $db = getDbMysqli();
        if (_setupTableHasRows($db, 'tblUsers') === true) {
            return false;
        }
        $restoring = _setupTableHasRows($db, 'tblRestoreInProgress') === true;
        /* Read again: a restore may have finished between the two reads above. */
        if (_setupTableHasRows($db, 'tblUsers') === true) {
            return false;
        }
        if (!$restoring) {
            return true;
        }
        error_log('[setup] no users, and a database restore has not finished (table tblRestoreInProgress)');
    } catch (\Throwable $e) {
        error_log('[setup] could not tell whether this is a first install: ' . $e->getMessage());
    }
    _answerSetupUnavailable();
}

/**
 * True if the table has a row, false if it is empty, null if there is no such
 * table. Any other problem is thrown. It asks the table itself, because the
 * database's list of tables also hides a table this login may not read.
 */
function _setupTableHasRows(\mysqli $db, string $table): ?bool
{
    try {
        $result = $db->query('SELECT 1 FROM `' . $table . '` LIMIT 1');
    } catch (\mysqli_sql_exception $e) {
        if ($e->getCode() === 1146) {   /* ER_NO_SUCH_TABLE */
            return null;
        }
        throw $e;
    }
    $found = $result->fetch_row() !== null;
    $result->free();
    return $found;
}

/** End the request: 503, a general message, nothing about the error. */
function _answerSetupUnavailable(): never
{
    $message = 'The service is temporarily unavailable. Please try again shortly.';
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 30');
        header('Cache-Control: no-store');
    }
    /* The Setup page's step-by-step runner reads this shape. */
    if (($_GET['format'] ?? '') === 'text') {
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo "STATUS: error\nERROR: {$message}\n";
        exit;
    }
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'error_page.php';
    renderErrorPage(503, ['title' => 'Temporarily unavailable', 'message' => $message, 'retryAfter' => 30]);
    exit;
}

/**
 * Create a new user account.
 *
 * @param string $username     Login username (will be lowercased)
 * @param string $password     Plaintext password (will be hashed)
 * @param string $displayName  Display name for the UI
 * @param string $role         User role ('global_admin', 'admin', 'editor', or 'user')
 * @param string $email        Optional email address (for password resets)
 * @return int The new user's ID
 * @throws RuntimeException If the username already exists
 */
function createUser(string $username, string $password, string $displayName, string $role = 'editor', string $email = ''): int
{
    $db = getDbMysqli();
    /* Preserve the case the user chose — the `Username` column is
       utf8mb4_unicode_ci, so uniqueness + login lookups remain
       case-insensitive without us lowercasing. */
    $username = trim($username);

    /* Validate role */
    if (!isset(ROLE_LEVELS[$role])) {
        throw new \RuntimeException('Invalid role: ' . $role);
    }

    /* Check for duplicate */
    $stmt = $db->prepare('SELECT COUNT(*) FROM tblUsers WHERE Username = ?');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ((int)($row[0] ?? 0) > 0) {
        throw new \RuntimeException('Username already exists.');
    }

    $stmt = $db->prepare('INSERT INTO tblUsers (Username, PasswordHash, DisplayName, Role, Email) VALUES (?, ?, ?, ?, ?)');
    $passHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $displayTrim = trim($displayName);
    $emailTrim   = trim($email);
    $stmt->bind_param('sssss',
        $username, $passHash, $displayTrim, $role, $emailTrim);
    $stmt->execute();
    $newUserId = (int)$db->insert_id;
    $stmt->close();

    /* Audit (#535). Password is hashed before insert and the hash
       never enters Details per project-rules.md §10. */
    logActivity(
        'user.create',
        'user',
        (string)$newUserId,
        [
            'username'     => $username,
            'display_name' => trim($displayName),
            'role'         => $role,
            'email'        => trim($email),
        ]
    );

    return $newUserId;
}

/**
 * Update a user's role. Enforces hierarchy rules:
 *   - Only global_admin can assign global_admin
 *   - Admin can assign up to 'admin' (not global_admin)
 *   - Cannot demote a global_admin unless you are also global_admin
 *
 * @param int    $userId      Target user ID
 * @param string $newRole     New role to assign
 * @param array  $actingUser  The user performing the change
 * @return bool True on success
 * @throws RuntimeException On permission violation
 */
function updateUserRole(int $userId, string $newRole, array $actingUser): bool
{
    if (!isset(ROLE_LEVELS[$newRole])) {
        throw new \RuntimeException('Invalid role: ' . $newRole);
    }

    $db = getDbMysqli();
    /* $actingUser comes from getCurrentUser() which is lowercase-
       aliased; match that shape when reading role. */
    $stmt = $db->prepare('SELECT Role AS role FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$target) throw new \RuntimeException('User not found.');

    $actingLevel = roleLevel($actingUser['role']);
    $targetLevel = roleLevel($target['role']);
    $newLevel    = roleLevel($newRole);

    /* Cannot promote above your own level */
    if ($newLevel > $actingLevel) {
        throw new \RuntimeException('Cannot assign a role higher than your own.');
    }

    /* Cannot demote someone at or above your level (unless you are global_admin) */
    if ($targetLevel >= $actingLevel && $actingUser['role'] !== 'global_admin') {
        throw new \RuntimeException('Cannot modify a user at or above your role level.');
    }

    /* Only global_admin can assign global_admin */
    if ($newRole === 'global_admin' && $actingUser['role'] !== 'global_admin') {
        throw new \RuntimeException('Only Global Admin can assign Global Admin role.');
    }

    $stmt = $db->prepare('UPDATE tblUsers SET Role = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
    $stmt->bind_param('si', $newRole, $userId);
    $stmt->execute();
    $stmt->close();

    /* Audit row (#535) — `before` / `after` makes the timeline
       readable in /manage/activity-log without joining anything. */
    logActivity(
        'auth.role_change',
        'user',
        (string)$userId,
        [
            'before' => ['role' => $target['role']],
            'after'  => ['role' => $newRole],
            'acting_user_id' => isset($actingUser['id']) ? (int)$actingUser['id'] : null,
        ]
    );

    /* Session-fixation defence (#531) — if the role change applies to
       the currently-signed-in user (e.g. self-demotion before
       handover, rare but possible), rotate the PHP session ID so
       any pre-change session token is invalidated. Other users'
       sessions are unaffected; their next requireAuth() picks up
       the new role from the DB regardless. */
    if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $userId) {
        initSession();
        session_regenerate_id(true);
    }

    return true;
}

/* =========================================================================
 * PASSWORD RESET
 * ========================================================================= */

/**
 * Generate a password reset token for a user.
 * The token is valid for 1 hour.
 *
 * @param string $usernameOrEmail Username or email to look up
 * @return array|null { token, user_id, username, email } or null if not found
 */
function generatePasswordResetToken(string $usernameOrEmail): ?array
{
    $db = getDbMysqli();
    $input = strtolower(trim($usernameOrEmail));

    /* Look up by username or email — same value bound twice (mysqli
       requires per-position binds). */
    $stmt = $db->prepare('SELECT Id, Username, Email FROM tblUsers WHERE (Username = ? OR Email = ?) AND IsActive = 1');
    $stmt->bind_param('ss', $input, $input);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) return null;

    /* A link is emailed, so this path makes one only for an account that has an email address.
       Asking for a reset here never replaces a link made by an administrator. */
    if (trim((string)($user['Email'] ?? '')) === '') return null;

    /* The one place a reset link is made (includes/password_reset_admin.php): it replaces any
       unused link under a row lock, stores only the SHA-256, and returns the raw token once. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'password_reset_admin.php';
    $made = passwordResetMint($db, (int)$user['Id'], RESET_HELP_KIND_EMAIL, null);
    $token = $made['token'];

    return [
        'token'    => $token,
        'user_id'  => (int)$user['Id'],
        'username' => $user['Username'],
        'email'    => $user['Email'],
    ];
}

/**
 * Validate a password reset token and return the associated user.
 *
 * @param string $token The reset token
 * @return array|null User data { id, username } or null if invalid/expired
 */
function validatePasswordResetToken(string $token): ?array
{
    $db = getDbMysqli();
    $hashedToken = hash('sha256', $token);
    $now = gmdate('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'SELECT t.UserId, u.Username
         FROM tblPasswordResetTokens t
         JOIN tblUsers u ON u.Id = t.UserId
         WHERE t.Token = ? AND t.ExpiresAt > ? AND t.Used = 0 AND u.IsActive = 1'
    );
    $stmt->bind_param('ss', $hashedToken, $now);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Reset a user's password using a valid reset token.
 *
 * A link can be used once: it is claimed with one UPDATE that changes exactly one row, in the same
 * transaction as the new password. A link made by a church or site administrator is also checked
 * against who may help whom at the moment it is used.
 *
 * @param string $token       The reset token
 * @param string $newPassword The new plaintext password
 * @return bool True on success
 */
function resetPassword(string $token, string $newPassword): bool
{
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'password_reset_admin.php';
    $db = getDbMysqli();
    $hashedToken = hash('sha256', $token);
    $columns     = resetHelpTokenColumnsReady($db);

    /* Never the token itself. No part of its hash is logged either, unless the link is known to be one
       that was emailed (`$emailedKind`, set only after the row has been read). Every other failure,
       including the ones before the kind is known, logs the reason only. */
    $emailedKind = false;
    $failLog = static function (string $reason) use ($hashedToken, &$emailedKind): void {
        $details = ['reason' => $reason];
        if ($emailedKind) {
            $details['token_prefix'] = substr($hashedToken, 0, 12);
        }
        logActivity('auth.password_reset', 'user', '', $details, 'failure');
    };

    /* A link that does not exist or has run out is refused BEFORE the slow password hash and before a
       transaction is opened. The claim below checks it again under the row lock. */
    if (validatePasswordResetToken($token) === null) {
        $failLog('invalid_or_expired_token');
        return false;
    }
    $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);

    $resetUserId = 0;
    $kind        = RESET_HELP_KIND_EMAIL;
    $issuerId    = 0;
    try {
        $db->begin_transaction();
        $now = gmdate('Y-m-d H:i:s');
        $sel = $columns
            ? 'SELECT t.UserId, t.Kind, t.IssuedByUserId FROM tblPasswordResetTokens t JOIN tblUsers u ON u.Id = t.UserId
                WHERE t.Token = ? AND t.ExpiresAt > ? AND t.Used = 0 AND u.IsActive = 1 FOR UPDATE'
            : 'SELECT t.UserId FROM tblPasswordResetTokens t JOIN tblUsers u ON u.Id = t.UserId
                WHERE t.Token = ? AND t.ExpiresAt > ? AND t.Used = 0 AND u.IsActive = 1 FOR UPDATE';
        $stmt = $db->prepare($sel);
        $stmt->bind_param('ss', $hashedToken, $now);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            $db->rollback();
            $failLog('invalid_or_expired_token');
            return false;
        }
        $resetUserId = (int)$row['UserId'];
        $kind        = $columns ? (string)$row['Kind'] : RESET_HELP_KIND_EMAIL;
        $issuerId    = $columns ? (int)($row['IssuedByUserId'] ?? 0) : 0;
        $emailedKind = $kind === RESET_HELP_KIND_EMAIL;

        /* A link made by an administrator is only good while the facts that allowed it still hold. */
        if ($kind !== RESET_HELP_KIND_EMAIL && !resetHelpRedeemAllowed($db, $row)) {
            $db->rollback();
            $failLog('link_no_longer_allowed');
            return false;
        }

        /* Claim the link: exactly one row must change, or somebody else already used it. */
        $claim = $db->prepare('UPDATE tblPasswordResetTokens SET Used = 1 WHERE Token = ? AND Used = 0 AND ExpiresAt > ?');
        $claim->bind_param('ss', $hashedToken, $now);
        $claim->execute();
        $claimed = $claim->affected_rows === 1;
        $claim->close();
        if (!$claimed) {
            $db->rollback();
            $failLog('invalid_or_expired_token');
            return false;
        }

        $up = $db->prepare('UPDATE tblUsers SET PasswordHash = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
        $up->bind_param('si', $hash, $resetUserId);
        $up->execute();
        $up->close();

        /* D-049 (#2300 W10): every reset, however the link was made, starts the 7 days in which only the
           30-day deletion is offered. The marker is written in the same unit as the password. */
        resetHelpWriteMarker($db, $resetUserId);
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        error_log('[resetPassword] ' . $e->getMessage());
        $failLog('try_again');
        return false;
    }

    /* After the password is saved: end every sign-in. It opens its own transaction, so it must come
       after the commit. If it fails, try once more, then say so loudly (the password HAS changed). */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api_tokens.php';
    $revoked = false;
    for ($try = 0; $try < 2 && !$revoked; $try++) {
        try {
            apiTokenRevokeAllForUser($db, $resetUserId, null, 'password_reset');
            $revoked = true;
        } catch (\Throwable $e) {
            error_log('[resetPassword] could not end sign-ins for user ' . $resetUserId . ' (try ' . ($try + 1) . '): ' . $e->getMessage());
        }
    }
    if (!$revoked) {
        error_log('[resetPassword] URGENT: password changed but sign-ins were NOT ended for user ' . $resetUserId);
    }

    /* #2300 W4 — tell the person, with the "This wasn't me" button. Best effort. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_security_notice.php';
    accountSecurityNotify($resetUserId, 'password_change', ['via' => 'reset']);

    if ($kind !== RESET_HELP_KIND_EMAIL) {
        try {
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'notifications.php';
            $church = ($kind === RESET_HELP_KIND_CHURCH && $issuerId > 0) ? resetHelpSharedChurchName($db, $issuerId, $resetUserId) : '';
            $words = resetHelpUsedNoticeWords($church);
            notifyUser($db, $resetUserId, 'reset_help_used', $words['title'], $words['body'], '/settings');
        } catch (\Throwable $e) {
            error_log('[resetPassword] notice failed: ' . $e->getMessage());
        }
    }

    /* Audit (#535). PasswordHash itself never goes into Details per the privacy contract in project-rules.md §10. */
    logActivity(
        'auth.password_reset',
        'user',
        (string)$resetUserId,
        ['method' => 'reset_token', 'kind' => $kind],
        'success',
        $resetUserId
    );

    return true;
}

/**
 * Generate a CSRF token and store it in the session.
 *
 * @return string The CSRF token
 */
function csrfToken(): string
{
    initSession();
    if (empty($_SESSION['csrf_token'])) {
        /* Small item 5 (#2395): the code names the person it was made for (".7"). A form opened by one
           person and sent after another signed in on the same browser carries the first person's number
           and is refused on the Origin route (see _csrfTokenPersonOk()). Not a secret; the random part
           is what the session check compares. */
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32)) . '.' . (int)($_SESSION['user_id'] ?? 0);
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validate a submitted CSRF token against the session.
 *
 * @param string $token The submitted token
 * @return bool True if valid
 */
function validateCsrf(string $token): bool
{
    initSession();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Split a Host-header authority into [host, port] — PURE. (#1709)
 *
 * ELI5: turns `example.com:8080` into "example.com" plus the number 8080, and
 * `example.com` into "example.com" plus "no port given".
 *
 * Detail: this is the counterpart of `parse_url(..., PHP_URL_HOST/PORT)` for a
 * value that is an AUTHORITY rather than a URL — `$_SERVER['HTTP_HOST']` cannot
 * be handed to parse_url() reliably (with no scheme, `example.com:8080` parses
 * as scheme `example.com` with path `8080`). Extracted as its own function so
 * `tests/php/test-csrf-same-origin.php` can drive it through the caller with no
 * MySQL and no session.
 *
 * IPv6 literals are handled explicitly: a bracketed host may itself contain
 * colons (`[::1]:8080`), so the port can only be the colon AFTER the closing
 * bracket. Splitting on the last colon without this check would turn `[::1]`
 * into host `[:` — a silent corruption that then fails every comparison.
 * parse_url() keeps the brackets on the host component (verified), so this
 * keeps them too and the two sides compare equal.
 *
 * The host is lower-cased; the port is an int, or NULL when none was stated.
 * A non-numeric trailing `:segment` is treated as part of the host rather than
 * as a port, so a malformed value fails the caller's comparison instead of
 * being silently reinterpreted.
 *
 * @param  string $authority Raw Host-header value, e.g. `example.com:8080`.
 * @return array{0:string,1:int|null} [lower-cased host, port or null]
 * @link https://datatracker.ietf.org/doc/html/rfc3986#section-3.2
 */
function _csrfSplitAuthority(string $authority): array
{
    $authority = trim($authority);
    if ($authority === '') {
        return ['', null];
    }

    /* IPv6 literal — the host is everything up to and including `]`. */
    if ($authority[0] === '[') {
        $close = strpos($authority, ']');
        if ($close === false) {
            return ['', null];              // malformed; caller rejects
        }
        $hostPart = substr($authority, 0, $close + 1);
        $rest     = substr($authority, $close + 1);
        $port     = null;
        if ($rest !== '' && $rest[0] === ':') {
            $digits = substr($rest, 1);
            if ($digits !== '' && ctype_digit($digits)) {
                $port = (int)$digits;
            } else {
                return ['', null];          // garbage after the bracket
            }
        } elseif ($rest !== '') {
            return ['', null];
        }
        return [strtolower($hostPart), $port];
    }

    $colon = strrpos($authority, ':');
    if ($colon === false) {
        return [strtolower($authority), null];
    }
    $digits = substr($authority, $colon + 1);
    if ($digits !== '' && ctype_digit($digits)) {
        return [strtolower(substr($authority, 0, $colon)), (int)$digits];
    }
    /* A colon that isn't a port (malformed) — keep it in the host so the
       comparison fails rather than silently matching a truncated host. */
    return [strtolower($authority), null];
}

/**
 * Robust CSRF check for same-origin AJAX writes — fixes the SPORADIC "CSRF error"
 * on long-lived editor pages (merge / delete / save).
 *
 * WHY: validateCsrf() above compares a token BAKED INTO THE PAGE at render against
 * $_SESSION['csrf_token']. On a long-lived single-page editor, that session token can
 * rotate / be GC'd / change across a multi-tab session while the page stays open — so
 * a perfectly legitimate POST then carries a STALE token and is rejected. That is the
 * intermittent failure the owner saw. (The v2 editor api2.php already sidesteps it.)
 *
 * This check does NOT depend on the baked token. It accepts the request when EITHER:
 *   (a) a valid session token was supplied (back-compat — existing callers still work), OR
 *   (b) it is a genuine same-origin AJAX request: the custom header X-Requested-With is
 *       present (a browser cannot set it on a CROSS-origin request without a CORS
 *       preflight this server never grants), AND — if an Origin or Referer header is
 *       present — its host matches this site (an explicit cross-origin host is rejected;
 *       an ABSENT Origin/Referer is allowed, since the custom header already proves
 *       same-origin and some privacy setups strip Referer).
 *
 * Either signal alone is an OWASP-recognised CSRF mitigation; together they are robust
 * and — crucially — never go stale. State-changing AJAX endpoints should call this
 * instead of validateCsrf() directly. Pass the submitted token (or null) for (a).
 *
 * Docs: https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
 *
 * @param string|null $token Submitted CSRF token (header/field), or null if none.
 * @return bool True if the request is a legitimate same-origin write.
 */
function validateCsrfRequest(?string $token = null): bool
{
    $ok = _validateCsrfRequestCore($token);
    if (!$ok) {
        /* #2395 — a refused form was invisible; now it leaves a line an admin can
           find in the activity log. logActivity() never throws outside a
           transaction; the guard is belt-and-braces. No token value is logged. */
        _csrfLog('auth.csrf_refused', 'failure', $token !== null && $token !== '');
    }
    return $ok;
}

/**
 * The request path with no query string or fragment, capped at 200 characters — PURE.
 * Logged instead of the full address because a query string can carry a csrf_token (small item 6, #2395).
 */
function _csrfSafePath(string $uri): string
{
    $cut = strcspn($uri, '?#');
    return substr(substr($uri, 0, $cut), 0, 200);
}

/**
 * Does the browser's own Sec-Fetch-Site header agree this request came from our own site? (small item 11)
 *
 * ELI5: modern browsers add a label saying where a request really came from. If it says "another site"
 * we refuse, even when the Origin looks right. Absent (older browsers) is fine: the other checks apply.
 *
 * @link https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Sec-Fetch-Site
 */
function _csrfSecFetchSiteOk(): bool
{
    $v = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    return $v === '' || $v === 'same-origin' || $v === 'none';
}

/**
 * A stale form code that names ANOTHER signed-in person is not accepted on the Origin routes
 * (small item 5, #2395). Codes with no person on them (older pages) and ".0" (made before anyone
 * signed in) are not blocked.
 */
function _csrfTokenPersonOk(?string $token): bool
{
    if ($token === null || $token === '' || !preg_match('/\.(\d+)$/', $token, $m)) {
        return true;
    }
    $for = (int)$m[1];
    return $for === 0 || $for === (int)($_SESSION['user_id'] ?? 0);
}

/**
 * Write one activity-log line about a CSRF decision (#2395). Never throws.
 */
function _csrfLog(string $action, string $result, bool $hadToken): void
{
    try {
        if (function_exists('logActivity')) {
            logActivity($action, 'request', '', [
                'path'      => _csrfSafePath((string)($_SERVER['REQUEST_URI'] ?? '')),
                'method'    => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
                'had_token' => $hadToken,
            ], $result, isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        }
    } catch (\Throwable $e) {
        /* logging must never change the verdict */
    }
}

/**
 * Is this an ordinary form POST that comes from our own site? (#2395) — PURE.
 *
 * ELI5: a browser always writes "I came from this exact address" in the Origin
 * header of a form POST, and a web page on another site cannot change it. If it
 * is exactly our own address, the form is ours, even if its hidden code is old.
 *
 * Detail: the rule is strict on purpose. Only POST. The Origin header must be
 * present (Referer alone is not enough), must not be "null", must be just
 * scheme://host[:port] (no path, no user-info, no spaces), the scheme must be
 * the one this request arrived on, and host AND port must equal ours, with a
 * trailing dot or a longer/shorter name refused. If a Referer is also present
 * it must agree. Anything else returns false and the caller falls back to the
 * hidden-code check, exactly as before.
 *
 * The no-Origin case (small item 4, #2395): a form POST that carries NO Origin header (a few strict
 * privacy settings, very old browsers) is not accepted here, even with a matching Referer. It falls back
 * to the hidden code, so such a person can still meet a "stale code" refusal. That is deliberate: Origin
 * is the one header a page on another site cannot change, and Referer alone is not strong enough. Modern
 * browsers always send Origin on a POST.
 *
 * The scheme (http / https) must match what this request arrived on, using X-Forwarded-Proto behind a
 * proxy. The script-request route in _validateCsrfRequestCore() deliberately does NOT check the scheme
 * (see case 17 of tests/php/test-csrf-same-origin.php and test-csrf-hardening.php); this ordinary-form
 * route can afford to, because a form rejected here still has the hidden code to fall back on.
 *
 * @link https://fetch.spec.whatwg.org/#origin-header
 * @link https://datatracker.ietf.org/doc/html/rfc6454#section-4
 */
function _csrfOriginMatchesSite(): bool
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return false;
    }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || !preg_match('#^(https?)://([A-Za-z0-9.\-\[\]:]+)$#', $origin, $m)) {
        return false; // absent, "null", has a path / user-info / space / odd scheme
    }
    $oScheme = strtolower($m[1]);
    $secure  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if ($oScheme !== ($secure ? 'https' : 'http')) {
        return false;
    }
    [$oHost, $oPort] = _csrfSplitAuthority($m[2]);
    [$hHost, $hPort] = _csrfSplitAuthority((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($oHost === '' || $hHost === '' || $oHost !== $hHost) {
        return false;
    }
    $default = $oScheme === 'https' ? 443 : 80;
    if (($oPort ?? $default) !== ($hPort ?? $default)) {
        return false;
    }
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '') {
        $rHost = parse_url($ref, PHP_URL_HOST);
        $rPort = parse_url($ref, PHP_URL_PORT);
        if (!is_string($rHost) || strtolower($rHost) !== $hHost
            || (($rPort !== null && $rPort !== false) ? (int)$rPort : $default) !== ($hPort ?? $default)) {
            return false;
        }
    }
    return true;
}

/** The checks behind validateCsrfRequest() (wrapped so refusals get logged). */
function _validateCsrfRequestCore(?string $token): bool
{
    /* (a) A valid session token still passes — zero behaviour change for callers
       whose baked token happens to be current. */
    if ($token !== null && $token !== '' && validateCsrf($token)) {
        return true;
    }

    /* (a2) #2395 — an ordinary form POST from our own exact origin passes even
       when its hidden code is stale (the code lives in a session that can be
       replaced while the page stays open). Logged when it rescued a form that
       carried a code, so the staleness stays measurable. */
    /* Small items 5 and 11: the browser's own label must not say "another site", and a stale code must
       not belong to a different signed-in person. */
    if (!_csrfSecFetchSiteOk() || !_csrfTokenPersonOk($token)) {
        return false;
    }
    if (_csrfOriginMatchesSite()) {
        if ($token !== null && $token !== '') {
            _csrfLog('auth.csrf_origin_accepted', 'success', true);
        }
        return true;
    }

    /* (b) Same-origin AJAX. The custom header is the strong signal — required. */
    if (empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        return false;
    }

    /* If Origin / Referer is present it MUST match this host AND port (#1709).
     *
     * ELI5: the browser writes our address two different ways in two different
     * headers — one keeps the port number, the other splits it off. Comparing
     * them as plain text therefore never matched on any site not running on the
     * standard port, and every save was refused.
     *
     * Detail: `$_SERVER['HTTP_HOST']` is the Host header VERBATIM, so it keeps
     * the port (`example.com:8080`). `parse_url($origin, PHP_URL_HOST)` returns
     * the host COMPONENT, which by definition excludes the port. The previous
     * `strcasecmp($h, $host)` compared `example.com` against `example.com:8080`
     * and could never be equal — so on a non-default port this whole
     * same-origin route was dead and every rule-#29 caller (the editor save,
     * duplicate-songs merge/delete, places-api, the editor API's POST gate)
     * fell back to needing the baked session token that route exists to stop
     * depending on.
     *
     * It also silently dropped the port from the comparison ENTIRELY, so a
     * genuinely different origin on the same host — `https://example.com:9090`
     * against a site on 443 — was accepted. Port is part of an origin
     * (RFC 6454 §4), so that was a real, if narrow, same-origin-policy hole.
     * Both are fixed by comparing host AND port.
     *
     * The request's port is resolved against the SCHEME THE HEADER STATES, not
     * against a scheme we infer for ourselves. That matters: behind a
     * TLS-terminating proxy this process cannot reliably tell http from https
     * (the very ambiguity `initSession()` above has to paper over with
     * X-Forwarded-Proto), and guessing wrong here would reject every legitimate
     * write. A browser builds Host and Origin from the SAME URL, so it omits
     * the port from both or from neither — making "explicit port, else this
     * scheme's default" an exact comparison on both sides rather than a guess.
     *
     * Consequence stated plainly: a cross-SCHEME origin (`http://example.com`
     * against an https deployment) still matches, because both reduce to the
     * same host and each side's own default port. That is deliberate — it is
     * same-SITE, HSTS is sent site-wide, and rejecting it would mean inferring
     * the request scheme, which is the proxy-fragile thing above. Pinned as
     * case 17 of tests/php/test-csrf-same-origin.php so changing it is a
     * conscious decision rather than a drift.
     *
     * https://datatracker.ietf.org/doc/html/rfc6454#section-4
     * https://www.php.net/manual/en/function.parse-url.php
     */
    $host    = (string)($_SERVER['HTTP_HOST'] ?? '');
    $sawHost = false;
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $hdr) {
        if (empty($_SERVER[$hdr])) {
            continue;
        }
        $raw    = (string)$_SERVER[$hdr];
        $h      = parse_url($raw, PHP_URL_HOST);
        /* Unparseable / relative value → no positive same-origin evidence. */
        if ($h === null || $h === false || $h === '') {
            return false;
        }
        $scheme = parse_url($raw, PHP_URL_SCHEME);
        $port   = parse_url($raw, PHP_URL_PORT);

        /* Default port for the scheme the header itself declares. NULL for any
           other scheme means "no default to fall back on", so an explicit port
           is then required on both sides to agree. */
        $defaultPort = match (strtolower((string)$scheme)) {
            'https' => 443,
            'http'  => 80,
            default => null,
        };

        [$reqHost, $reqPort] = _csrfSplitAuthority($host);
        if ($reqHost === '') {
            return false;
        }

        $headerPort  = ($port !== null && $port !== false) ? (int)$port : $defaultPort;
        $requestPort = $reqPort ?? $defaultPort;

        if (strcasecmp((string)$h, $reqHost) !== 0 || $headerPort !== $requestPort) {
            return false;
        }
        $sawHost = true;
    }

    /* (c) #1388 — BOTH absent is no longer enough on its own.
     *
     * ELI5: the custom header proves a browser didn't send this from another
     * site. It does NOT prove the request came from a browser at all. We now
     * also want to see where it came from.
     *
     * Detail: X-Requested-With alone rests entirely on the browser's inability
     * to set a custom header cross-origin without a CORS preflight this server
     * never grants. That is sound for browsers, but any non-browser client can
     * set it freely, and it leaves no positive evidence of origin. Per the Fetch
     * spec, browsers send `Origin` on EVERY request whose method is not GET or
     * HEAD — so a genuine same-origin POST from a real browser always carries
     * one, whatever the Referrer-Policy. Absent BOTH headers therefore means
     * "not a browser POST", and we fall back to requiring a valid session token
     * (checked as (a) above, which already failed if we reached here).
     * https://fetch.spec.whatwg.org/#origin-header
     *
     * Logged, not silent. This tightens the exact path #1590 built to stop the
     * sporadic editor "CSRF error", so if it ever rejects a legitimate caller
     * the operator gets a line naming the endpoint instead of a mystery. */
    if (!$sawHost) {
        error_log(sprintf(
            '[csrf] rejected %s %s — X-Requested-With present but no Origin/Referer and no valid token',
            (string)($_SERVER['REQUEST_METHOD'] ?? '?'),
            _csrfSafePath((string)($_SERVER['REQUEST_URI'] ?? '?'))
        ));
        return false;
    }

    return true;
}

/* =========================================================================
 * USER PROFILE MANAGEMENT
 * ========================================================================= */

/**
 * Change a user's password (by user ID).
 * Invalidates all existing API tokens for the user.
 *
 * @param int    $userId      Target user ID
 * @param string $newPassword New plaintext password
 * @return bool
 */
function changeUserPassword(int $userId, string $newPassword): bool
{
    $db = getDbMysqli();
    $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
    $stmt = $db->prepare('UPDATE tblUsers SET PasswordHash = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
    $stmt->bind_param('si', $hash, $userId);
    $stmt->execute();
    $stmt->close();

    /* Invalidate all API tokens (force re-login). PR 3 H4: the ONE door (also cancels automatic sign-in keys + push). */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api_tokens.php';
    apiTokenRevokeAllForUser($db, $userId, null, 'password_change_admin');

    /* Session-fixation defence (#531) — if the password change applies
       to the current /manage/ session, rotate the PHP session ID
       alongside the bearer-token wipe above so a stolen pre-change
       session can't continue to act as the user. */
    $isSelf = (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $userId);

    /* #2300 W4 — tell the person, with the "This wasn't me" button. Best effort. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_security_notice.php';
    accountSecurityNotify($userId, 'password_change', ['via' => $isSelf ? 'self' : 'admin']);

    if ($isSelf) {
        initSession();
        session_regenerate_id(true);
        /* Re-check finding 6: ending "all" sign-ins also ended THIS browser's, so the next page would sign the
           person out right after a success message. Give this browser a fresh sign-in; if that cannot be
           saved, the short password-only life applies (the password was just typed, so it is trusted). */
        if (mintCrossSurfaceAuthToken($userId) !== '') {
            $_SESSION['admin_token_checked'] = time();
            unset($_SESSION['admin_password_only_until'], $_SESSION['admin_password_only_since'], $_SESSION['admin_password_fp']);
        } else {
            adminStartPasswordOnlySession($hash);
        }
    }

    /* Audit (#535). The new hash itself never enters Details per
       the privacy contract in project-rules.md §10. */
    logActivity(
        'auth.password_change',
        'user',
        (string)$userId,
        ['self' => $isSelf]
    );

    return true;
}

/**
 * Update a user's profile fields (display name, email) from an ADMIN path.
 *
 * The rules (a changed address becomes unconfirmed, is refused if another account uses it, cancels
 * waiting links, and is logged) live in ONE place: accountProfileApply() in includes/account_profile.php.
 * An administrator editing someone else needs no extra proof; an administrator changing the address of
 * their OWN account is sent to the account page, where the current password is asked for.
 *
 * @param int      $userId      Target user ID
 * @param string   $displayName New display name
 * @param string   $email       New email address
 * @param int|null $actorId     The administrator making the change
 * @return array{ok:bool,status:int,reason:string,emailChanged?:bool,oldEmail?:string,newEmail?:string}
 */
function updateUserProfile(int $userId, string $displayName, string $email, ?int $actorId = null): array
{
    require_once dirname(__DIR__, 2) . '/includes/account_profile.php';
    $db = getDbMysqli();
    $opts = ['actorId' => $actorId ?? $userId];
    if ($actorId !== null && $actorId === $userId) {
        $opts['reauth'] = static fn(): array => [
            'ok' => false, 'status' => 401, 'reason' => 'reauth_required',
            'message' => 'Use your account settings to change your own email address.',
        ];
    }
    $result = accountProfileApply($db, $userId, $displayName, $email, $opts);
    if ($result['ok'] && ($result['emailChanged'] ?? false)) {
        accountProfileSendChangeEmails($userId, trim($displayName), (string)$result['oldEmail'], (string)$result['newEmail']);
    }
    return $result;
}

/**
 * Rename a user (admin path — no password verification, since the
 * caller has already been authorised by the surrounding admin check).
 * Validation mirrors auth_register: lowercased, [a-z0-9_.\-], 3–100
 * chars. Returns false on validation failure or uniqueness collision;
 * caller should surface a friendly message.
 *
 * @param int    $userId      Target user ID
 * @param string $newUsername Desired username
 * @param string &$error      Set to a human-readable message on failure
 * @return bool
 */
function renameUser(int $userId, string $newUsername, ?string &$error = null): bool
{
    /* Preserve case the user picked. Validation allows upper + lower
       letters; the `ci` collation on Username still enforces unique-
       across-case, so nobody can create "Alice" if "alice" exists. */
    $newUsername = trim($newUsername);
    if (strlen($newUsername) < 3
        || strlen($newUsername) > 100
        || !preg_match('/^[A-Za-z0-9_.\-]+$/', $newUsername)) {
        $error = 'Username must be 3–100 characters (letters, numbers, _, -, . only).';
        return false;
    }

    $db = getDbMysqli();
    $stmt = $db->prepare('SELECT Id FROM tblUsers WHERE Username = ? AND Id <> ?');
    $stmt->bind_param('si', $newUsername, $userId);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    if ($exists) {
        $error = 'Username is already taken.';
        return false;
    }

    /* Capture old username before the update so the audit row can
       carry both halves of the rename. (#535) */
    $oldStmt = $db->prepare('SELECT Username FROM tblUsers WHERE Id = ?');
    $oldStmt->bind_param('i', $userId);
    $oldStmt->execute();
    $row = $oldStmt->get_result()->fetch_row();
    $oldStmt->close();
    $oldUsername = (string)($row[0] ?? '');

    $stmt = $db->prepare('UPDATE tblUsers SET Username = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
    $stmt->bind_param('si', $newUsername, $userId);
    $stmt->execute();
    $stmt->close();

    logActivity(
        'auth.username_change',
        'user',
        (string)$userId,
        [
            'before' => ['username' => $oldUsername],
            'after'  => ['username' => $newUsername],
        ]
    );

    /* #2300 W4 — tell the person, with the "This wasn't me" button. Best effort. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_security_notice.php';
    accountSecurityNotify($userId, 'username_change', ['oldUsername' => $oldUsername, 'newUsername' => $newUsername]);

    return true;
}

/**
 * Activate or deactivate a user account — THE ONE ACCOUNT-STATE WRITER (#1698).
 *
 * ELI5: switches an account off (or back on), and while it is off, ends
 * everything it was in the middle of.
 *
 * WHY THIS IS THE ONLY PLACE `IsActive` AND `Status` ARE WRITTEN TOGETHER.
 * The two columns carry ONE fact between them, with an invariant:
 *
 *      IsActive = (Status === 'active')
 *
 * `IsActive` is what every authentication path filters on — `getAuthenticatedUser()`
 * plus thirteen enforcement points in this file — and `Status` is what
 * distinguishes a reversible DISABLE from an anonymised-tombstone ERASE. A
 * second writer that set one without the other would produce an account that
 * reads as active on one surface and closed on another, and nothing would go
 * red. So both live here, and `accountErase()` is the only other writer (it sets
 * `Status='deleted'` + `IsActive=0` in the same statement, for the same reason).
 *
 * The `Status` write is COLUMN-GATED: migrations are web-run from
 * /manage/setup-database and three docroots share one MySQL, so an un-migrated
 * install keeps the pre-#1698 behaviour exactly — `IsActive` alone, which is
 * still the lock, and `userStateFromRow()` still classifies it correctly.
 *
 * REFUSES TO REACTIVATE A TOMBSTONE. An erased account's identity is gone —
 * username replaced by a reserved placeholder, email and password hash blanked,
 * private rows deleted. Flipping `IsActive` back to 1 would produce a signed-out
 * husk that nothing can log into but that every "active users" count and
 * last-global-admin guard would believe in. Enforced HERE rather than only in
 * the admin UI, because a guard that lives in a form is a guard the API does not
 * have.
 *
 * @param int  $userId   Target user ID
 * @param bool $isActive True to activate, false to deactivate
 * @return bool True on success; FALSE when refused (target is an erased tombstone).
 */
function setUserActive(int $userId, bool $isActive): bool
{
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
        . DIRECTORY_SEPARATOR . 'user_status.php';

    $db = getDbMysqli();
    $statusReady = userStatusColumnReady($db);

    /* The tombstone guard. Only askable once the column exists — before that no
       tombstone can exist, because nothing has ever written one. */
    if ($isActive && $statusReady) {
        $stmt = $db->prepare('SELECT Status FROM tblUsers WHERE Id = ? LIMIT 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($row !== null && userStateFromRow(null, (string)$row[0]) === 'deleted') {
            logActivity(
                'user.activate',
                'user',
                (string)$userId,
                ['reason' => 'refused_erased_account'],
                'failure'
            );
            return false;
        }
    }

    $isActiveInt = $isActive ? 1 : 0;
    if ($statusReady) {
        /* ONE statement, so there is no window in which the two columns
           disagree — the invariant is not "kept in sync", it is written
           atomically. `StatusChangedAt` is UTC_TIMESTAMP() into a DATETIME
           (rule #20): these rows outlive the session that wrote them. */
        $newStatus = $isActive ? 'active' : 'disabled';
        $stmt = $db->prepare(
            'UPDATE tblUsers
                SET IsActive = ?, Status = ?, StatusChangedAt = UTC_TIMESTAMP(),
                    UpdatedAt = CURRENT_TIMESTAMP
              WHERE Id = ?'
        );
        $stmt->bind_param('isi', $isActiveInt, $newStatus, $userId);
    } else {
        $stmt = $db->prepare('UPDATE tblUsers SET IsActive = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
        $stmt->bind_param('ii', $isActiveInt, $userId);
    }
    $stmt->execute();
    $stmt->close();

    /* #2300 W10: switching an account back on never lets a deletion that is already due fire straight away. Its
       date moves to at least 7 days ahead, and its reminder mark is cleared. */
    if ($isActive) {
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
        accountDeletionExtendOnReactivate($db, $userId);
    }

    /* If deactivating, invalidate all their tokens */
    if (!$isActive) {
        /* PR 3 H4: the ONE door (also cancels automatic sign-in keys + push). */
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api_tokens.php';
        apiTokenRevokeAllForUser($db, $userId, null, 'deactivated');

        /* #1698 — end any Live Follow session this user is HOSTING. The auth
           lock already stops them broadcasting further, but a session left
           marked active keeps appearing to congregants as a live service that
           will never advance again. Ending it eagerly is the same reasoning as
           revoking the tokens above: the lock stops NEW actions, and anything
           already in flight should be closed rather than left hanging.
           Table-existence-gated — `tblLiveFollowSessions` arrives with a
           migration, and mysqli under STRICT throws on a missing table. */
        try {
            $probe = $db->prepare(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblLiveFollowSessions' LIMIT 1"
            );
            $probe->execute();
            $hasSessions = $probe->get_result()->fetch_row() !== null;
            $probe->close();
            if ($hasSessions) {
                $stmt = $db->prepare('UPDATE tblLiveFollowSessions SET IsActive = 0 WHERE HostUserId = ? AND IsActive = 1');
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $_e) {
            /* Best-effort courtesy, never a reason to leave the account
               enabled: the deactivation itself has already committed. */
            error_log('[setUserActive] could not end hosted sessions: ' . $_e->getMessage());
        }
    }

    /* Audit (#535) — `user.activate` / `user.deactivate` so the action
       label is unambiguous in the timeline. */
    logActivity(
        $isActive ? 'user.activate' : 'user.deactivate',
        'user',
        (string)$userId
    );

    return true;
}

/**
 * ERASE a user account — anonymised tombstone, not a row removal (#1698).
 *
 * ELI5: empties the account and blanks the person behind it, while leaving
 * anything they had already published working for everybody else.
 *
 * ⚠ THE NAME IS UNCHANGED ON PURPOSE, THE BEHAVIOUR IS NOT. This used to be
 * `DELETE FROM tblUsers WHERE Id = ?`, relying on the FK graph's cascades to
 * take the rest. Two call sites (`manage/users.php`, `admin_user_delete`) invoke
 * it and neither needed to change, so it keeps its name — but what it now does
 * is delegate to `accountErase()`, which:
 *   - deletes every private row the FK graph declares `ON DELETE CASCADE`,
 *     i.e. exactly what the old hard delete destroyed;
 *   - NULLs the behavioural/analytics columns, i.e. exactly what the old hard
 *     delete's `ON DELETE SET NULL` produced for those tables;
 *   - re-freezes the user's live share links first, so a link somebody else
 *     bookmarked keeps serving what it showed a moment ago instead of falling
 *     back to a months-old snapshot;
 *   - scrubs every PII column and leaves an inactive, anonymous tombstone row
 *     so ownership/attribution FKs keep resolving and nothing is orphaned.
 *
 * The full reasoning, including why a genuine hard purge is deliberately NOT
 * built, is in includes/account_lifecycle.php's header.
 *
 * TRANSACTION: this function owns one, because both its callers are plain page
 * actions with no surrounding transaction of their own. The self-service
 * `account_delete` endpoint deliberately does NOT come through here — it has its
 * own FOR UPDATE lock, re-auth and idempotency to keep atomic, so it calls
 * `accountErase()` inside its own transaction.
 *
 * AUDIT — the strict convention, deliberately changed. This used to log the
 * erased user's username, display name, role and email into `tblActivityLog`,
 * which partly defeats the scrub it now performs (the log outlives the account
 * and is readable by every admin). `account_delete` has always refused to, and
 * that is the convention adopted here: the numeric id ONLY. Reversing it is one
 * line, if the owner would rather have the forensics.
 *
 * @param int $userId Target user ID
 * @return bool True when the account was erased; false when there was no such user.
 * @throws AccountEraseException when the migration has not run, or the live FK
 *         graph has drifted (see accountErase()). Callers surface the message —
 *         never fall back to a hard delete.
 */
function deleteUser(int $userId): bool
{
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
        . DIRECTORY_SEPARATOR . 'account_lifecycle.php';

    $db = getDbMysqli();

    $db->begin_transaction();
    try {
        $result = accountErase($db, $userId);
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_ignore) { /* best-effort */ }
        throw $e;
    }

    /* Audit (#535/#1698) — numeric id only. No username, no email, no display
       name, no role. Same shape as `account.delete`. */
    logActivity(
        'user.delete',
        'user',
        (string)$userId,
        [
            'mode'            => 'anonymised_tombstone',
            'tokens_revoked'  => $result['tokensRevoked'],
            'shares_refrozen' => $result['sharesRefrozen'],
            'tables_cleared'  => count($result['deleted']),
            'tables_nulled'   => count($result['nulled']),
        ]
    );

    return true;
}

/**
 * Get a user by ID.
 *
 * @param int $userId User ID
 * @return array|null User row or null
 */
function getUserById(int $userId): ?array
{
    $db = getDbMysqli();
    /* Aliased to lowercase keys so callers in manage/users.php can read
       $target['role'] / ['username'] / ['is_active'] consistently with
       getCurrentUser() and the main user listing query. */
    $stmt = $db->prepare(
        'SELECT Id AS id,
                Username AS username,
                DisplayName AS display_name,
                Email AS email,
                Role AS role,
                GroupId AS group_id,
                IsActive AS is_active,
                CreatedAt AS created_at,
                UpdatedAt AS updated_at
         FROM tblUsers WHERE Id = ?'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/* =========================================================================
 * EMAIL LOGIN (MAGIC LINK / CODE) — Passwordless Authentication
 *
 * Supports two verification modes:
 *   1. Magic link: email contains a URL with ?token=<48-char hex>
 *   2. Code entry: email contains a 6-digit code the user enters manually
 * Both expire after 10 minutes and are single-use.
 * ========================================================================= */

/**
 * Resolve an email address to EXACTLY ONE active, email-VERIFIED account.
 *
 * ELI5: "whose account is this address? — and only answer if there is exactly
 * one answer and that person has actually proved the address is theirs."
 *
 * SECURITY — THE ACCOUNT-TAKEOVER KILL (#1635). tblUsers.Email has no UNIQUE
 * constraint (it is `NOT NULL DEFAULT ''`, and every passwordless/no-email row
 * shares ''), so an attacker can register an account carrying the VICTIM's
 * address with a password the attacker knows. Any lookup that picks a winner
 * from several matches — or that accepts an `EmailVerified = 0` row — will
 * eventually hand the victim's session, invitation or membership to that
 * planted account. Both refusals are therefore load-bearing:
 *
 *   - EXACTLY ONE match. Zero is "unknown"; two or more is UNRESOLVABLE, and
 *     guessing (the old `ORDER BY Id ASC LIMIT 1`, which deterministically
 *     preferred the OLDEST row, i.e. the attacker's) is the bug.
 *   - That one match must be EmailVerified = 1. Only the mailbox owner can
 *     flip that bit, so an unverified claim on someone else's address is
 *     worth nothing.
 *
 * This is deliberately the SAME rule the Sign-in-with-Apple auto-link already
 * applies (api.php::_authAppleMapAccountTxn() step (c), #1402) — that path was
 * hardened first and this one was not, which is what #1635 found. Keep the two
 * in step; do not invent a third rule.
 *
 * IsActive = 1 is part of the MATCH SET, not a post-filter, and that choice is
 * deliberate: a deactivated row cannot be logged into anyway, and excluding it
 * gives an admin a one-click remediation for a planted duplicate (deactivate
 * the impostor and the victim's address resolves cleanly again) instead of
 * requiring a row deletion.
 *
 * Case handling: tblUsers is `COLLATE=utf8mb4_unicode_ci` and Email carries no
 * column-level override, so `Email = ?` is already case-INSENSITIVE — which is
 * itself security-relevant (a `Victim@Example.com` plant must collide with
 * `victim@example.com`, not slip past as a distinct address). Comparing with
 * `Email = ?` rather than `LOWER(Email) = ?` keeps idx_Email usable.
 *
 * @param \mysqli     $db     Shared connection (rule #5 — never open one here).
 * @param string      $email  Address to resolve; normalised internally.
 * @param string|null $reason OUT — why null was returned, for SERVER-SIDE logs
 *                            only: 'invalid_email' | 'no_match' | 'ambiguous'
 *                            | 'unverified'. NEVER surface this to a caller:
 *                            the distinction is exactly what an attacker wants.
 * @return int|null The user's Id, or null (see $reason).
 */
function resolveVerifiedAccountByEmail(\mysqli $db, string $email, ?string &$reason = null): ?int
{
    $reason = null;
    $email  = mb_strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $reason = 'invalid_email';
        return null;
    }

    /* No LIMIT and no ORDER BY on purpose — we need the COUNT of matches to
       detect ambiguity. A LIMIT 1 here would silently re-create the bug. */
    $stmt = $db->prepare('SELECT Id, EmailVerified FROM tblUsers WHERE Email = ? AND IsActive = 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $matches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (count($matches) === 0) { $reason = 'no_match';  return null; }
    if (count($matches) > 1)   { $reason = 'ambiguous'; return null; }
    if ((int)$matches[0]['EmailVerified'] !== 1) { $reason = 'unverified'; return null; }

    return (int)$matches[0]['Id'];
}

/**
 * Generate an email login token and 6-digit code for a given email address.
 *
 * If the email matches an existing user, the token is linked to that user.
 * Rate-limited: max 5 requests per email per hour.
 *
 * @param string $email    The email address to send the login link/code to
 * @param string $clientIp The requesting IP address (for rate limiting)
 * @return array{token: string, code: string, userId: int|null, isNewUser: bool}|null
 *               Null if rate-limited, email is invalid, or the address cannot
 *               be resolved to a single verified account (#1635). The caller
 *               MUST answer all of those identically — see api.php's
 *               `auth_email_login_request` case.
 */
function generateEmailLoginToken(string $email, string $clientIp = ''): ?array
{
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $db = getDbMysqli();

    /* Rate limit: max 5 requests per email per hour */
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tblEmailLoginTokens
         WHERE Email = ? AND CreatedAt > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ((int)($row[0] ?? 0) >= 5) {
        return null; /* Rate limited */
    }

    /* Check if a user already exists with this email.
       #1635 (SECURITY) — this used to be
           SELECT Id FROM tblUsers WHERE Email = ? AND IsActive = 1
           ORDER BY Id ASC LIMIT 1
       whose #1093 BUG-4 rationale was only that the tiebreak be STABLE. Stable
       is not the same as safe: with no UNIQUE on Email, `ORDER BY Id ASC`
       deterministically prefers the OLDEST row — so an attacker who registers
       the victim's address BEFORE the victim always wins the tiebreak, and the
       consume path below (_completeEmailLoginTxn) then stamps EmailVerified = 1
       on the attacker's row. The victim sees a completely normal login into an
       account whose password the attacker knows.
       The fix is to stop tiebreaking at all: resolve through the shared
       verified + unambiguous resolver, and REFUSE rather than pick. */
    $resolveReason = null;
    $userId = resolveVerifiedAccountByEmail($db, $email, $resolveReason);

    if ($userId === null && $resolveReason !== 'no_match') {
        /* 'ambiguous' | 'unverified' | 'invalid_email' → refuse to mint a
           token at all. Returning null puts us on the caller's existing
           "rate limited or no such account" branch, which answers with the
           SAME non-committal 200 as every other outcome — the refusal must not
           become an oracle telling an attacker "that address is registered but
           unverified" or "that address has a duplicate". The distinction is
           recorded HERE, server-side only. (This is the log row api.php's
           `auth_email_login_request` comment has always claimed the resolver
           writes; before #1635 it did not exist.) */
        logActivity(
            'auth.login_email_request',
            '',
            '',
            ['email' => $email, 'reason' => $resolveReason],
            'failure'
        );
        return null;
    }
    /* 'no_match' keeps the pre-existing first-login behaviour: $userId stays
       null and verification creates a brand-new account for the address. */

    /* Generate token (48-char hex raw, sha256-hashed on disk) and
       code (6-digit numeric, plaintext on disk).
       Code stays plaintext on purpose: ~20 bits of entropy is too low
       for hashing to add real defence (a 1M-entry rainbow is trivial),
       so we rely on the existing single-use + 10-minute expiry +
       email-scoped lookup. The high-entropy Token is the magic-link
       leg; that one we do hash. (#898 follow-up) */
    $token = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256', $token);
    $code  = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + 600); /* 10 minutes */

    /* Invalidate any previous unused tokens for this email */
    $stmt = $db->prepare(
        'UPDATE tblEmailLoginTokens SET Used = 1 WHERE Email = ? AND Used = 0'
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->close();

    /* Insert new token. UserId is nullable when the email doesn't
       match an existing user yet (first-login flow); mysqli passes
       NULL correctly with type 'i' when the bound variable is null.
       The Token column stores the SHA-256 hex hash of the raw
       token; the raw token is returned to the caller and only ever
       leaves the server inside the outbound email body. */
    $stmt = $db->prepare(
        'INSERT INTO tblEmailLoginTokens (Email, UserId, Token, Code, ExpiresAt, IpAddress)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('sissss',
        $email, $userId, $tokenHash, $code, $expiresAt, $clientIp);
    $stmt->execute();
    $stmt->close();

    return [
        'token'     => $token,
        'code'      => $code,
        'userId'    => $userId,
        'isNewUser' => ($userId === null),
    ];
}

/**
 * Verify an email login token (magic link mode).
 *
 * @param string $token The 48-char hex token from the magic link
 * @return array{userId: int|null, email: string}|null Null if invalid/expired
 */
function verifyEmailLoginToken(string $token): ?array
{
    $token = trim($token);
    if ($token === '' || strlen($token) > 64) {
        return null;
    }

    $db = getDbMysqli();
    /* Hash the supplied raw token and look up by hash (#898 follow-up).
       Raw tokens never enter the table; storing only the sha256 hex
       means a DB dump can't be replayed against the verify endpoint. */
    $tokenHash = hash('sha256', $token);
    $stmt = $db->prepare(
        'SELECT Id, Email, UserId FROM tblEmailLoginTokens
         WHERE Token = ? AND Used = 0 AND ExpiresAt > NOW()'
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    /* Mark as used */
    $rowId = (int)$row['Id'];
    $stmt = $db->prepare('UPDATE tblEmailLoginTokens SET Used = 1 WHERE Id = ?');
    $stmt->bind_param('i', $rowId);
    $stmt->execute();
    $stmt->close();

    return [
        'userId' => $row['UserId'] ? (int)$row['UserId'] : null,
        'email'  => $row['Email'],
    ];
}

/**
 * Verify an email login code (manual code entry mode).
 *
 * @param string $email The email address the code was sent to
 * @param string $code  The 6-digit code entered by the user
 * @return array{userId: int|null, email: string}|null Null if invalid/expired
 */
function verifyEmailLoginCode(string $email, string $code): ?array
{
    $email = mb_strtolower(trim($email));
    $code  = trim($code);

    if ($email === '' || $code === '' || !preg_match('/^\d{6}$/', $code)) {
        return null;
    }

    $db = getDbMysqli();
    $stmt = $db->prepare(
        'SELECT Id, Email, UserId FROM tblEmailLoginTokens
         WHERE Email = ? AND Code = ? AND Used = 0 AND ExpiresAt > NOW()
         ORDER BY CreatedAt DESC LIMIT 1'
    );
    $stmt->bind_param('ss', $email, $code);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    /* Mark as used */
    $rowId = (int)$row['Id'];
    $stmt = $db->prepare('UPDATE tblEmailLoginTokens SET Used = 1 WHERE Id = ?');
    $stmt->bind_param('i', $rowId);
    $stmt->execute();
    $stmt->close();

    return [
        'userId' => $row['UserId'] ? (int)$row['UserId'] : null,
        'email'  => $row['Email'],
    ];
}

/**
 * Complete the email login flow: find or create the user, mark email as
 * verified, update login stats, and generate a bearer token.
 *
 * @param string      $email       Verified email address
 * @param int|null    $userId      Existing user ID (null if new user)
 * @param string|null $deviceName  #1409 OPTIONAL client-declared device name
 *                                 — never required, byte-identical login
 *                                 for any caller that omits it (the default
 *                                 null).
 * @param string|null $platform    #1409 OPTIONAL 'apple'|'android'|'web'.
 * @param string|null $appVersion  #1409 OPTIONAL client app version string.
 * @param string|null $installId   PR 3 step H1: OPTIONAL install id; mints inside the login transaction so
 *                                 the same install's older sign-in is replaced atomically.
 * @return array{token: string, user: array} Bearer token and user info
 */
function completeEmailLogin(string $email, ?int $userId, ?string $deviceName = null, ?string $platform = null, ?string $appVersion = null, ?string $installId = null): array
{
    $db = getDbMysqli();

    /* #1011 — atomic find-or-create + token issue. Old bug: the new-user
       row was INSERTed (and committed under autocommit), then a failed
       follow-up read threw an uncaught 500 — leaving the user in the DB
       while the client saw an error. The whole flow now runs in ONE
       transaction: it either fully commits or fully rolls back, and a
       missing post-upsert row raises a clear exception instead of
       indexing a null record. (InnoDB; on a MyISAM build begin/commit are
       no-ops but the explicit null-guard still prevents the crash.) */
    $db->begin_transaction();
    try {
        $result = _completeEmailLoginTxn($db, $email, $userId, $installId);
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_ignore) { /* best-effort */ }
        throw $e;
    }

    /* #1409 — OPTIONAL device metadata, written OUTSIDE the login
       transaction (mirrors auth_login/auth_apple's own post-insert write in
       api.php): a metadata-store hiccup must never turn a successful login
       into a failed one. require_once here (not assumed pre-loaded) so this
       function stays self-sufficient regardless of which caller context
       reaches it. */
    if (!empty($result['token'])) {
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                  . DIRECTORY_SEPARATOR . 'api_tokens.php';
        apiTokenDeviceMetaStore($db, hash('sha256', (string)$result['token']), $deviceName, $platform, $appVersion);
    }

    return $result;
}

/**
 * Inner body of completeEmailLogin(), executed inside the transaction
 * opened by the wrapper above. Returns { token, user } on success or
 * throws (which the wrapper rolls back). (#1011)
 *
 * @return array{token: string, user: array}
 */
function _completeEmailLoginTxn(\mysqli $db, string $email, ?int $userId, ?string $installId = null): array
{
    if ($userId === null) {
        /* Create a new user from the email address */
        $username = strstr($email, '@', true); /* Part before @ */
        $username = preg_replace('/[^a-z0-9_.\-]/', '', mb_strtolower($username));
        if (strlen($username) < 3) {
            $username = 'user_' . bin2hex(random_bytes(3));
        }

        /* Ensure username uniqueness — same prepared statement reused
           across iterations, with $username as the bound variable
           that we update each time. */
        $baseUsername = $username;
        $counter = 1;
        $countStmt = $db->prepare('SELECT COUNT(*) FROM tblUsers WHERE Username = ?');
        $countStmt->bind_param('s', $username);
        while (true) {
            $countStmt->execute();
            $row = $countStmt->get_result()->fetch_row();
            if ((int)($row[0] ?? 0) === 0) break;
            $username = $baseUsername . $counter;
            $counter++;
        }
        $countStmt->close();

        /* First user gets global_admin, others get user.

           FOR UPDATE (#1388). This runs inside the #1011 transaction, but a
           plain COUNT takes no locks — under REPEATABLE READ two concurrent
           genesis logins can BOTH read 0 and both insert a global_admin. The
           window is small and only exists on a virgin install, but the payoff
           is the highest privilege in the system, and a fresh deploy where two
           people click their magic links together is exactly when it opens.

           ELI5: "nobody's here yet, so I'm the boss" — asked by two people at
           once, both hear yes. FOR UPDATE makes the second one wait.

           FOR UPDATE takes a lock the concurrent transaction must wait for, so
           the loser re-reads 1 and gets 'user'. On an empty table InnoDB takes
           a gap lock, which is what makes the zero-row case serialise at all.
           https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html */
        $stmt = $db->prepare('SELECT COUNT(*) FROM tblUsers FOR UPDATE');
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        $role = ((int)($row[0] ?? 0) === 0) ? 'global_admin' : 'user';

        $displayName = ucfirst($baseUsername);
        $emptyPwHash = '';
        $stmt = $db->prepare(
            'INSERT INTO tblUsers (Username, Email, EmailVerified, PasswordHash, DisplayName, Role)
             VALUES (?, ?, 1, ?, ?, ?)'
        );
        $stmt->bind_param('sssss',
            $username, $email, $emptyPwHash, $displayName, $role);
        $stmt->execute();
        $userId = (int)$db->insert_id;
        $stmt->close();
    } else {
        /* Existing user — mark email as verified */
        $stmt = $db->prepare('UPDATE tblUsers SET EmailVerified = 1 WHERE Id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }

    /* Update login stats */
    $stmt = $db->prepare(
        'UPDATE tblUsers SET LastLoginAt = NOW(), LoginCount = LoginCount + 1 WHERE Id = ?'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();

    /* Fetch user record */
    $stmt = $db->prepare(
        'SELECT Id, Username, DisplayName, Email, Role FROM tblUsers WHERE Id = ?'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    /* #1011 — never index a null row. If the just-upserted user can't be
       read back, something is wrong; throw so the wrapper rolls the whole
       flow back (no orphaned account) and the caller returns a clean
       error instead of a 500 mid-response. */
    if (!is_array($user)) {
        throw new \RuntimeException(
            'completeEmailLogin: user row not found after upsert (id ' . (int)$userId . ')'
        );
    }

    /* Generate API bearer token (30-day expiry).
       #1975 device-meta: applied by the CALLER completeEmailLogin() via
       apiTokenDeviceMetaStore() once this txn returns the token (see the
       apiTokenDeviceMetaStore call above), so this inner mint intentionally
       does not write it itself. */
    /* C3 (epic #2180): through the ONE token maker; `null` meta because the caller
       writes the device details after this transaction (see above). */
    /* H1: the install id (when the app sent one) is recorded here, inside this transaction; a named
       argument skips the by-reference expiry. */
    $token = apiTokenMint($db, (int)$userId, null, 'email', installId: $installId);

    return [
        'token' => $token,
        'user'  => [
            'id'           => (int)$user['Id'],
            'username'     => $user['Username'],
            'display_name' => $user['DisplayName'],
            'email'        => $user['Email'],
            'role'         => $user['Role'],
        ],
    ];
}

/* =========================================================================
 * EMAIL VERIFICATION (#898)
 *
 * Single-use tokens that flip tblUsers.EmailVerified 0 -> 1 when
 * consumed. Backed by tblEmailVerificationTokens; raw token is only
 * ever in the email body (delivery via EmailService); the table
 * stores the SHA-256 hash so a DB dump never leaks live tokens.
 * Default lifetime: 24 hours.
 * ========================================================================= */

/**
 * Issue an email-verification token for a user. Caller is responsible
 * for delivering the raw token via EmailService::sendTemplate(
 * 'email-verification', ...). Any prior unused tokens for this user
 * are invalidated to keep one outstanding token per user at a time.
 *
 * @return array{token:string, expiresAt:string}|null Null if the user
 *         doesn't exist or has no email on file.
 */
function generateEmailVerificationToken(int $userId): ?array
{
    $db = getDbMysqli();

    /* Look up the email + active status. */
    $stmt = $db->prepare('SELECT Email, IsActive FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || (string)($row['Email'] ?? '') === '' || (int)$row['IsActive'] !== 1) {
        return null;
    }
    $email = (string)$row['Email'];

    /* 48-char hex (24 random bytes) raw token; SHA-256 hash on disk. */
    $token = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256', $token);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400); /* 24 hours */

    /* Drop any prior outstanding tokens for this user. Single-token
       invariant matches the password-reset table's
       DELETE-then-INSERT pattern. */
    $stmt = $db->prepare('DELETE FROM tblEmailVerificationTokens WHERE UserId = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare(
        'INSERT INTO tblEmailVerificationTokens (TokenHash, UserId, Email, ExpiresAt) VALUES (?, ?, ?, ?)'
    );
    $stmt->bind_param('siss', $tokenHash, $userId, $email, $expiresAt);
    $stmt->execute();
    $stmt->close();

    return ['token' => $token, 'expiresAt' => $expiresAt];
}

/**
 * Consume an email-verification token. On success, flips
 * tblUsers.EmailVerified to 1 and marks the row Used.
 *
 * @return array{userId:int, email:string}|null Null if the token is
 *         invalid, expired, already used, or the address has changed
 *         since issuance (anti-spoof: don't verify a stale address).
 */
function consumeEmailVerificationToken(string $token): ?array
{
    $token = trim($token);
    if ($token === '' || strlen($token) > 64) {
        return null;
    }

    $db = getDbMysqli();
    $tokenHash = hash('sha256', $token);
    $now = gmdate('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'SELECT t.UserId, t.Email AS TokenEmail, u.Email AS CurrentEmail
           FROM tblEmailVerificationTokens t
           JOIN tblUsers u ON u.Id = t.UserId
          WHERE t.TokenHash = ? AND t.ExpiresAt > ? AND t.Used = 0 AND u.IsActive = 1'
    );
    $stmt->bind_param('ss', $tokenHash, $now);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }
    /* Anti-spoof: the user's email must still match the address that
       was on file when the token was issued. If the user changed it
       in the meantime the old verification link must not be honoured. */
    if (mb_strtolower((string)$row['TokenEmail']) !== mb_strtolower((string)$row['CurrentEmail'])) {
        return null;
    }

    $userId = (int)$row['UserId'];
    $stmt = $db->prepare('UPDATE tblUsers SET EmailVerified = 1 WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare('UPDATE tblEmailVerificationTokens SET Used = 1 WHERE TokenHash = ?');
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $stmt->close();

    return ['userId' => $userId, 'email' => (string)$row['CurrentEmail']];
}
