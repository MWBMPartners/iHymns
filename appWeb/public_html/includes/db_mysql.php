<?php

declare(strict_types=1);

/**
 * iHymns — MySQLi Database Connection
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Every single page in this app that needs to read or write the database —
 * every song, every admin screen, every migration script — gets its
 * connection to MySQL from this one small file. Think of it as the one
 * phone line into the database office: instead of every page dialling a
 * fresh number (slow, and easy to get wrong), everyone picks up the SAME
 * line that's already connected. This is the single most-loaded file in
 * the whole codebase (well over 200 other files `require_once` it), so
 * a bug here would not break one page — it would break EVERY page at once.
 * That is why the two functions below (`getDbMysqli()` and
 * `bindParamSafe()`) are deliberately small, defensive, and slow to change.
 *
 * PURPOSE
 * -------
 * Provides a shared MySQLi connection for song data queries.
 * Credentials are loaded from appWeb/.auth/db_credentials.php.
 * Connection is created once per request and reused (singleton pattern) —
 * see rule #5 in `.claude/CLAUDE.md`: this is the ONE place `new mysqli(...)`
 * is allowed to appear in the normal request-serving path (standalone CLI
 * migration/backup scripts under `appWeb/.sql/` are the one documented
 * exception — they run outside a web request and read credentials
 * themselves, see that folder's own scripts for why).
 *
 * USAGE:
 *   require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
 *   $db = getDbMysqli();
 *   $stmt = $db->prepare("SELECT * FROM songs WHERE song_id = ?");
 *
 * @requires PHP 8.1+ with mysqli extension
 * @see .claude/CLAUDE.md rule #5   the "never instantiate mysqli directly" convention this file exists to satisfy
 * @link https://www.php.net/manual/en/book.mysqli.php   PHP's own mysqli extension manual
 */

/* =========================================================================
 * DIRECT ACCESS PREVENTION
 * ========================================================================= */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* #2137 review round 8 — songRelocateIsTransactionFatal(), the ONE list of
   database errors that have already ended the caller's whole transaction.
   getDbMysqli() is called from inside every save's transaction, so its one
   catch starts by passing those errors back, like every catch a transaction
   can reach (tests/php/test-transaction-catch-audit.php checks that).
   transaction_fatal.php loads nothing else. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

/* =========================================================================
 * LOAD CREDENTIALS
 * ========================================================================= */

$_dbCredentialsFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (file_exists($_dbCredentialsFile) && !defined('DB_HOST')) {
    require_once $_dbCredentialsFile;
}

/* =========================================================================
 * CONNECTION FACTORY
 * ========================================================================= */

/** @var mysqli|null Cached MySQLi connection */
$_mysqliConnection = null;

/**
 * Get the shared MySQLi database connection.
 *
 * ELI5: "give me the database connection" — the first time anything on this
 * page calls this, it dials MySQL for real; every OTHER call in the SAME
 * page load just hands back that same already-connected line instead of
 * dialling again.
 *
 * Creates the connection on first call and reuses it for subsequent calls
 * within the same PHP request.
 *
 * @return mysqli
 * @throws RuntimeException If credentials are missing or connection fails
 */
function getDbMysqli(): mysqli
{
    global $_mysqliConnection;

    if ($_mysqliConnection !== null) {
        /* Verify the cached handle is still alive. The bulk migration
           runner in /manage/setup-database.php iterates many migration
           scripts in one PHP request, and it's easy for a script to
           call $mysqli->close() on the singleton — every subsequent
           caller would otherwise get back a closed handle and fail on
           the first prepare(). Touching `thread_id` on a closed
           connection throws under MYSQLI_REPORT_STRICT (set below);
           catching that lets us null the cache and reconnect below
           without a wasted MySQL ping round-trip. (#745) */
        try {
            $_ = $_mysqliConnection->thread_id;
            return $_mysqliConnection;
        } catch (\Throwable $_e) {
            /* @lock-check-ignore: drops a dead connection; the next query reports a database that is gone. */
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 8: the guard here too, although nothing in this try touches the database today — so a later change to it cannot make this catch swallow an error that has ended the transaction */
            $_mysqliConnection = null;
        }
    }

    /* #2497: the activity log's own writing has found the database out of reach;
       say so at once instead of waiting again. */
    if (!empty($GLOBALS['_ihymnsDbUnreachable'])) {
        throw new \mysqli_sql_exception('The database could not be reached', 2002);
    }

    /* Verify credentials are loaded */
    if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS') || !defined('DB_NAME')) {
        throw new \RuntimeException(
            'MySQL credentials not configured. '
            . 'Copy appWeb/.auth/db_credentials.example.php to appWeb/.auth/db_credentials.php '
            . 'and fill in your MySQL details.'
        );
    }

    /* This one line is WHY every failing query in this app THROWS instead of
       returning `false` — mysqli's default mode is the old-PHP style where
       you have to remember to check every single call yourself. Turning
       STRICT reporting on here, once, for the whole app, means a broken
       query can never be silently ignored (see the "never treat query() as
       returning false" red flag in .claude/CLAUDE.md). */
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $port = defined('DB_PORT') ? (int)DB_PORT : 3306;         // 3306 is MySQL's own default port
    $charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'; // utf8mb4, not utf8 — MySQL's "utf8" can't hold every emoji/character

    $brief = (int)($GLOBALS['_ihymnsDbBriefSeconds'] ?? 0);
    $_mysqliConnection = $brief > 0
        ? _openDbMysqliBriefly($brief, $port)
        : new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, $port);
    $_mysqliConnection->set_charset($charset);

    return $_mysqliConnection;
}

/**
 * A connection that gives up after a few seconds (#2497). Only the activity
 * log's end-of-request writing asks for this (dbUseBriefTimeouts()): it runs
 * after the page is made, and a database that never answers must not hold the
 * request open for the usual 60 seconds. Page connections are not changed.
 *
 * A failure is remembered, so the request does not wait a second time.
 *
 * @link https://www.php.net/manual/en/mysqli.options.php
 */
function _openDbMysqliBriefly(int $seconds, int $port): mysqli
{
    try {
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, $seconds);
        $db->options(MYSQLI_OPT_READ_TIMEOUT, $seconds);   /* also bounds the wait for the server's greeting */
        $db->real_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME, $port);
        return $db;
    } catch (\mysqli_sql_exception $e) {
        /* @lock-check-ignore: opening a connection; no transaction exists on it. */
        $GLOBALS['_ihymnsDbUnreachable'] = true;
        throw $e;
    }
}

/** From now on, a NEW connection in this request gives up after $seconds (#2497). */
function dbUseBriefTimeouts(int $seconds = 2): void
{
    $GLOBALS['_ihymnsDbBriefSeconds'] = $seconds;
}

/**
 * Is this Throwable a MySQL CONNECTION / availability failure — server down,
 * unreachable, too many connections, handshake/auth, unknown DB, or missing
 * credentials — as opposed to an ordinary query error (which should stay a
 * 500)? The public entry points map a true result to a transient 503 +
 * Retry-After so a DB outage degrades gracefully (WS-K #1021).
 *
 * ELI5: tells the difference between "the database itself is unreachable
 * right now" (show a friendly "try again shortly" page) and "this ONE
 * query has a bug" (that's a real error and should look like one, not get
 * papered over as a maintenance blip).
 *
 * @param \Throwable $e
 * @return bool
 */
function isDbConnectionFailure(\Throwable $e): bool
{
    if ($e instanceof \mysqli_sql_exception) {
        /* Client-side connect/lost errors (20xx) + server-side availability
           errors (10xx). Ordinary query errors — ER_DUP_ENTRY 1062 etc. —
           are deliberately excluded so genuine app bugs still surface as 500. */
        return in_array($e->getCode(), [
            2002, 2003, 2004, 2005, 2006, 2012, 2013,  /* can't connect / lost / handshake */
            1040, 1045, 1049, 1129, 1203,              /* too many conns / access denied / unknown DB / host blocked / per-user limit */
        ], true);
    }
    return $e instanceof \RuntimeException
        && str_contains($e->getMessage(), 'MySQL credentials not configured');
}

/**
 * Defensive `bind_param` wrapper. Asserts that the type-string length
 * matches the number of bound variables BEFORE calling
 * `$stmt->bind_param`, so a typo throws a clear error naming the
 * calling site rather than mysqli's generic "Number of elements in
 * type definition string doesn't match number of bind variables"
 * which is easy to misattribute to a query-level problem.
 *
 * ELI5: `bind_param('issi', $a, $b, $c)` is PHP's way of plugging real
 * values into a query's `?` placeholders, one letter of the type-string
 * per value ('i' = integer, 's' = string, and so on). Get the number of
 * letters wrong — one too many or too few — and mysqli's own error
 * message is generic enough that nobody can tell WHICH of the app's
 * thousands of queries broke. This wrapper checks the count itself
 * first and names the caller in the error, so the fix is a five-second
 * grep instead of a bisect.
 *
 * Motivated by #923 — a one-character typo in
 * `activity_log.php`'s INSERT type string (`'isssssssssssssi'`,
 * 15 chars vs 14 placeholders) caused every logActivity() call to
 * silently fail for hours after #919's deploy. The function-level
 * try/catch swallowed mysqli's exception to a single error_log line
 * and `tblActivityLog` got nothing — the audit trail went dark.
 *
 * Helper signature:
 *
 *     bindParamSafe(string $context, \mysqli_stmt $stmt,
 *                   string $types, mixed ...$args): bool
 *
 *     - $context: short descriptor of the calling site, used in
 *                 the thrown error so the maintainer can find it
 *                 without grepping. e.g. 'logActivity INSERT'.
 *     - $stmt:    the prepared statement to bind against.
 *     - $types:   the mysqli type-string ('issssi' etc.).
 *     - $args:    the variables, varargs.
 *
 * Throws \RuntimeException with a clear message when length(types)
 * !== count(args). Otherwise delegates to $stmt->bind_param() and
 * returns its bool.
 *
 * Adoption: incremental — use in any new bind_param site, plus
 * targeted retrofit of files where the regression originated
 * (activity_log.php at minimum). The full repo-wide sweep is
 * tracked in #926's "out of scope" section as a separate concern.
 */
function bindParamSafe(string $context, \mysqli_stmt $stmt, string $types, mixed ...$args): bool
{
    $expected = strlen($types);
    $given    = count($args);
    if ($expected !== $given) {
        throw new \RuntimeException(sprintf(
            'bind_param mismatch in %s: type string has %d chars (%s) but %d args were passed',
            $context,
            $expected,
            $types,
            $given
        ));
    }
    return $stmt->bind_param($types, ...$args);
}
