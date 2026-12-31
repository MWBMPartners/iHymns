<?php

declare(strict_types=1);

/**
 * iHymns — the daily account-deletion run (#2300)
 *
 * ELI5: a web address that one scheduled job on the hosting panel calls once a day. Each call sends the
 * "your account will be deleted soon" reminders that are due and erases the accounts whose 30 days are up.
 *
 * DETAIL:
 * - POST only. The key is read ONLY from the `X-Account-Deletion-Key` header (never from the address, so it
 *   cannot end up in a log) and compared with `hash_equals()`.
 * - 503 with no body: no key has been generated yet, or the database is not reachable or not ready.
 *   403 with no body: wrong or missing key. 405: not a POST. 200: counts only, never a name or an address.
 * - Reached ONLY through the extensionless `.htaccess` alias `/account-deletion-run`; the `.php` name is
 *   blocked by the site's own rule. `tests/php/test-endpoint-routing.php` derives that from the tree.
 * - Rate limited per address, failing open.
 *
 * @see includes/account_deletion.php  accountDeletionRunBatch() — the one run
 * @link https://www.php.net/manual/en/function.hash-equals.php
 */

/* First: record this request (#2497). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php';
requestLogStart('account_deletion_run');

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'read_rate_limit.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion_gate.php';
installGlobalActivityLogHandlers('account_deletion_run');

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

/** End the request with a status and no body. */
function _accountDeletionRunNoBody(int $status): void
{
    http_response_code($status);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    _accountDeletionRunNoBody(405);
}

/* A database restore is replacing the accounts: erase nobody until it has finished (#2375). */
if (isRestorePause()) {
    _accountDeletionRunNoBody(503);
}

try {
    enforceReadRateLimitKeyed('account_deletion_run', 6);
} catch (\Throwable $e) {
    /* fail open */
}

try {
    $db = getDbMysqli();
    $expected = (string)(getAppSettingStrict(ACCOUNT_DELETION_RUNNER_KEY, '') ?? '');
} catch (\Throwable $e) {
    _accountDeletionRunNoBody(503);
}
if ($expected === '') {
    _accountDeletionRunNoBody(503);
}

$provided = (string)($_SERVER['HTTP_X_ACCOUNT_DELETION_KEY'] ?? '');
if ($provided === '' || !hash_equals($expected, $provided)) {
    _accountDeletionRunNoBody(403);
}

try {
    $counts = accountDeletionRunBatch($db);
} catch (\Throwable $e) {
    _accountDeletionRunNoBody(503);
}
if (!empty($counts['notReady'])) {
    _accountDeletionRunNoBody(503);
}

header('Content-Type: application/json; charset=UTF-8');
echo activityLogJsonEncode(['ok' => true, 'counts' => $counts], JSON_UNESCAPED_SLASHES);
