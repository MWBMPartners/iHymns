<?php

declare(strict_types=1);

/**
 * iHymns - deleting an account after 30 days (#2300, plan phase W10, D-035, D-049)
 * ============================================================================
 *
 * ELI5
 * ----
 * A person can ask for their account to be deleted. We pick a date 30 days away, sign them out
 * everywhere and hide their public page. If they sign in again before the date, the deletion is
 * cancelled. Three days before the date we send one reminder email. A daily run erases the accounts
 * whose date has come. "Delete now" still exists, as a separate choice.
 * This file is the ONE place that decides these things. Nothing else may change the three deletion
 * columns on a person's row except this file and the eraser (`accountErase()`), and the rule is
 * checked from the source tree by tests/php/test-account-deletion-rules.php.
 *
 * Detailed
 * --------
 *  - The rules are PURE functions of a facts array (no database, no clock): accountDeletionMayPurge(),
 *    accountDeletionReminderDue(), accountDeletionMayDeleteNow(), accountDeletionGapExceeded(). An
 *    unknown or missing fact means "do not erase".
 *  - Every date is the DATABASE clock (`UTC_TIMESTAMP()` / `UNIX_TIMESTAMP()`), never the PHP clock,
 *    so three sites sharing one database cannot disagree. The three columns are `DATETIME` holding UTC,
 *    so they are turned into seconds with plain arithmetic (`TIMESTAMPDIFF` from 1970), which does not
 *    depend on a session time zone. `LastLoginAt` and the sign-in expiry are `TIMESTAMP` columns and
 *    are read with `UNIX_TIMESTAMP()`.
 *  - accountDeletionRequest() and accountDeletionCancel() are single statements that run inside the
 *    caller's transaction (they never begin or commit one).
 *  - accountDeletionRunBatch() is the daily run: reminders first, then erasures, about 20 accounts at
 *    a time, one account per transaction, under a database lock so two runs cannot overlap.
 *  - LONG-GAP GUARD: if the last successful run was more than 7 days ago (or there never was one),
 *    nothing is erased in this run. Every overdue account is moved 7 days ahead instead. This protects
 *    people after a long outage or an old database restore, when somebody's cancellation may have
 *    been lost.
 *  - A person who has any live sign-in, or who logged in after asking, is never erased: the run
 *    cancels the deletion instead. This catches any sign-in route that forgot to cancel.
 *  - A disabled account is held, not erased. When it is switched on again its date moves at least
 *    7 days ahead (accountDeletionExtendOnReactivate()).
 *  - Plain neutral wording everywhere; the log gets numeric ids only.
 *
 * @see includes/account_deletion_gate.php   the per-channel switch and the runner key setting
 * @see includes/account_lifecycle.php       accountErase(), the eraser this calls
 * @see account-deletion-run.php             the daily address
 * @see tests/php/test-account-deletion-rules.php
 * @link https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_get-lock
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** How long a person has to change their mind. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

const ACCOUNT_DELETION_DAYS = 30;
/** How many days before the date the reminder email goes out. */
const ACCOUNT_DELETION_REMINDER_DAYS = 3;
/** The number of days an overdue or re-enabled account is moved ahead. Also the long-gap limit. */
const ACCOUNT_DELETION_HOLD_DAYS = 7;
/** At most this many accounts are handled in one run. */
const ACCOUNT_DELETION_BATCH = 20;
/** The fallback run starts only when the last run is older than this many hours. */
const ACCOUNT_DELETION_FALLBACK_HOURS = 26;
/** The settings row holding the UTC time of the last successful run (not a secret). */
const ACCOUNT_DELETION_LAST_RUN_KEY = 'account_deletion_last_run';
/** The settings row holding the UTC time the fallback last took its turn. It is separate from the daily run's row. */
const ACCOUNT_DELETION_FALLBACK_KEY = 'account_deletion_fallback_last';
/** The named database lock that keeps two runs from overlapping. */
const ACCOUNT_DELETION_RUN_LOCK = 'ihymns_account_deletion_run';
/** The named database lock that keeps the last global administrator from being removed. */
const ACCOUNT_DELETION_ADMIN_LOCK = 'ihymns_global_admin_guard';
/** The words of every answer a client may branch on (rule #35: status plus reason, never the sentence). */
const ACCOUNT_DELETION_REASONS = ['invalid_when', 'grace_unavailable', 'recent_account_help'];
/** The two values `when` may have. Anything else is refused. */
const ACCOUNT_DELETION_WHEN = ['grace', 'now'];

/* =========================================================================
 * PURE RULES
 * ========================================================================= */

/**
 * May this account be erased by the daily run right now?
 *
 * ELI5: a checklist. Every line must say "yes, erase", otherwise the answer is no, and the answer
 * also says what to do instead: leave it, cancel the deletion, or hold it.
 *
 * Facts (all required; a missing or odd one means "skip"): now, requestedAt, dueAt (seconds, or null),
 * isActive (bool), status ('active' or another word), hasLiveSignIn (bool), lastLoginAt (seconds or null),
 * isLastGlobalAdmin (bool).
 *
 * @param array<string,mixed> $f
 * @return array{ok:bool,action:string,reason:string} action is erase | cancel | hold | skip
 */
function accountDeletionMayPurge(array $f): array
{
    $int = static fn($v): ?int => (is_int($v) || (is_string($v) && ctype_digit($v))) ? (int)$v : null;
    $now = $int($f['now'] ?? null);
    $req = $int($f['requestedAt'] ?? null);
    $due = $int($f['dueAt'] ?? null);
    $skip = static fn(string $why): array => ['ok' => false, 'action' => 'skip', 'reason' => $why];
    if ($now === null || !array_key_exists('requestedAt', $f) || !array_key_exists('dueAt', $f)) {
        return $skip('unknown_time');
    }
    if ($req === null || $due === null) {
        return $skip('nothing_waiting');
    }
    if (!isset($f['isActive'], $f['hasLiveSignIn'], $f['isLastGlobalAdmin']) || !is_bool($f['isActive'])
        || !is_bool($f['hasLiveSignIn']) || !is_bool($f['isLastGlobalAdmin'])) {
        return $skip('unknown_fact');
    }
    if ($now < $due) {
        return $skip('not_due');
    }
    if ($now - $req < ACCOUNT_DELETION_DAYS * 86400) {
        return $skip('too_soon');
    }
    if ($f['isActive'] !== true || ($f['status'] ?? 'active') !== 'active') {
        return $skip('not_active');
    }
    $login = $int($f['lastLoginAt'] ?? null);
    if ($f['hasLiveSignIn'] === true || ($login !== null && $login > $req)) {
        return ['ok' => false, 'action' => 'cancel', 'reason' => 'signed_in_again'];
    }
    if ($f['isLastGlobalAdmin'] === true) {
        return ['ok' => false, 'action' => 'hold', 'reason' => 'last_global_admin'];
    }
    return ['ok' => true, 'action' => 'erase', 'reason' => 'due'];
}

/**
 * Is the 3-day reminder due for this account?
 *
 * Facts: now, dueAt, reminderSentAt (seconds or null), hasEmail (bool), isActive (bool).
 * Due from exactly 3 days before the date up to the date itself; once only.
 *
 * @param array<string,mixed> $f
 */
function accountDeletionReminderDue(array $f): bool
{
    $now = $f['now'] ?? null;
    $due = $f['dueAt'] ?? null;
    if (!is_int($now) || !is_int($due)) {
        return false;
    }
    if (($f['reminderSentAt'] ?? null) !== null) {
        return false;
    }
    if (($f['hasEmail'] ?? false) !== true || ($f['isActive'] ?? false) !== true) {
        return false;
    }
    return $now < $due && ($due - $now) <= ACCOUNT_DELETION_REMINDER_DAYS * 86400;
}

/**
 * May this person use "Delete now"? Not for 7 days after the password was reset or the email address
 * changed (D-049). An unreadable marker counts as "not recently" so an install without the marker table
 * keeps working; the caller decides how to treat a read error.
 *
 * @param array{recentlyHelped?:mixed} $f
 * @return array{ok:bool,reason:string}
 */
function accountDeletionMayDeleteNow(array $f): array
{
    if (($f['recentlyHelped'] ?? false) === true) {
        return ['ok' => false, 'reason' => 'recent_account_help'];
    }
    return ['ok' => true, 'reason' => 'ok'];
}

/**
 * Was the last successful run so long ago that nothing may be erased in this one? Never having run
 * counts as a long gap (nothing has proved the cancellations are up to date).
 */
function accountDeletionGapExceeded(?int $lastRunTs, int $now): bool
{
    if ($lastRunTs === null) {
        return true;
    }
    return ($now - $lastRunTs) > ACCOUNT_DELETION_HOLD_DAYS * 86400;
}

/**
 * Is the fallback run due: has the last run been more than 26 hours ago?
 */
function accountDeletionFallbackDue(?int $lastRunTs, int $now): bool
{
    return $lastRunTs === null || ($now - $lastRunTs) > ACCOUNT_DELETION_FALLBACK_HOURS * 3600;
}

/**
 * The value of `when` in an account_delete request: 'grace' or 'now', and NOTHING else.
 * A request with no `when` at all means 'now', because installed Apple apps do not send it. A present
 * but unknown value is refused (null), never guessed.
 */
function accountDeletionWhen(array $body): ?string
{
    if (!array_key_exists('when', $body)) {
        return 'now';
    }
    $w = $body['when'];
    return (is_string($w) && in_array($w, ACCOUNT_DELETION_WHEN, true)) ? $w : null;
}

/* =========================================================================
 * DATABASE
 * ========================================================================= */

/** How many of the three deletion columns exist. Throws when the database cannot say. */
function accountDeletionColumnCount(\mysqli $db): int
{
    $st = $db->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers'
           AND COLUMN_NAME IN ('DeletionRequestedAt','DeletionDueAt','DeletionReminderSentAt')"
    );
    $st->execute();
    $n = (int)($st->get_result()->fetch_row()[0] ?? 0);
    $st->close();
    return $n;
}

/** Do all three deletion columns exist? A database error counts as no. (Memoised per connection.) */
function accountDeletionColumnsReady(\mysqli $db): bool
{
    static $memo = [];
    $key = spl_object_id($db);
    if (array_key_exists($key, $memo)) {
        return $memo[$key];
    }
    try {
        $ok = accountDeletionColumnCount($db) === 3;
    } catch (\Throwable $_e) {
        /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
        $ok = false;
    }
    return $memo[$key] = $ok;
}

/** Seconds now, by the database clock. */
function accountDeletionDbNow(\mysqli $db): int
{
    $r = $db->query('SELECT UNIX_TIMESTAMP()');
    return (int)($r->fetch_row()[0] ?? 0);
}

/**
 * Ask for a deletion in 30 days. Only if nothing is waiting already. Runs in the caller's transaction.
 *
 * @return array{new:bool,dueAt:?string} dueAt is a UTC "Y-m-d H:i:s" text, or null when the columns are missing
 */
function accountDeletionRequest(\mysqli $db, int $userId): array
{
    if ($userId <= 0 || !accountDeletionColumnsReady($db)) {
        return ['new' => false, 'dueAt' => null];
    }
    $st = $db->prepare('SELECT DeletionDueAt FROM tblUsers WHERE Id = ? FOR UPDATE');
    $st->bind_param('i', $userId);
    $st->execute();
    $row = $st->get_result()->fetch_row();
    $st->close();
    if ($row === null) {
        return ['new' => false, 'dueAt' => null];
    }
    if ($row[0] !== null) {
        return ['new' => false, 'dueAt' => (string)$row[0]];
    }
    $days = ACCOUNT_DELETION_DAYS;
    $up = $db->prepare(
        'UPDATE tblUsers SET DeletionRequestedAt = UTC_TIMESTAMP(), DeletionDueAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY),
                DeletionReminderSentAt = NULL WHERE Id = ? AND DeletionDueAt IS NULL'
    );
    $up->bind_param('ii', $days, $userId);
    $up->execute();
    $new = $up->affected_rows === 1;
    $up->close();
    $st = $db->prepare('SELECT DeletionDueAt FROM tblUsers WHERE Id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $due = $st->get_result()->fetch_row();
    $st->close();
    return ['new' => $new, 'dueAt' => $due !== null && $due[0] !== null ? (string)$due[0] : null];
}

/**
 * Cancel a waiting deletion. ONE conditional statement. Never refused by the saving pause, the switch or
 * a rate limit: cancelling must always work.
 *
 * @param bool $activeOnly true = only an active account (used when a sign-in is being made)
 * @return bool whether anything changed
 */
function accountDeletionCancel(\mysqli $db, int $userId, string $why, bool $activeOnly = false): bool
{
    if ($userId <= 0 || !accountDeletionColumnsReady($db)) {
        return false;
    }
    $sql = 'UPDATE tblUsers SET DeletionRequestedAt = NULL, DeletionDueAt = NULL, DeletionReminderSentAt = NULL
             WHERE Id = ? AND DeletionDueAt IS NOT NULL' . ($activeOnly ? ' AND IsActive = 1' : '');
    $st = $db->prepare($sql);
    $st->bind_param('i', $userId);
    $st->execute();
    $changed = $st->affected_rows > 0;
    $st->close();
    if ($changed && function_exists('logActivity')) {
        try {
            logActivity('account.deletion_cancelled', 'user', (string)$userId, ['why' => $why], 'success', $userId);
        } catch (\Throwable $_e) { /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */ /* bookkeeping never changes the answer */ }
    }
    return $changed;
}

/**
 * When a disabled account is switched on again, its date moves to at least 7 days ahead and its reminder
 * mark is cleared, so it is never erased the moment it comes back.
 */
function accountDeletionExtendOnReactivate(\mysqli $db, int $userId): void
{
    if ($userId <= 0 || !accountDeletionColumnsReady($db)) {
        return;
    }
    $days = ACCOUNT_DELETION_HOLD_DAYS;
    $st = $db->prepare(
        'UPDATE tblUsers SET DeletionDueAt = GREATEST(DeletionDueAt, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)),
                DeletionReminderSentAt = NULL WHERE Id = ? AND DeletionDueAt IS NOT NULL'
    );
    $st->bind_param('ii', $days, $userId);
    $st->execute();
    $st->close();
}

/* ---- signing in cancels a waiting deletion ---- */

/**
 * The one place a sign-in is checked against a waiting deletion. Called first thing by the one token maker
 * (apiTokenMint) and by the /manage password sign-in, BEFORE any sign-in is made.
 *
 * ELI5: when somebody signs in, any deletion that was waiting is cancelled, and we make a note to tell them.
 * If the account has been erased or switched off, no sign-in may be made for it at all, so this refuses.
 *
 * Detailed: runs in the caller's transaction, if there is one. The cancel is a single conditional update on
 * an ACTIVE account. When it changes nothing, the account is read to make sure it is still active; a closed
 * account throws, because a sign-in made for a blank tombstone would be a sign-in for nobody. Does nothing
 * (and throws nothing) when the three deletion columns are not there yet.
 *
 * @return bool true when a waiting deletion was cancelled by this call
 * @throws \RuntimeException when the account is erased or switched off
 */
function accountDeletionOnSignIn(\mysqli $db, int $userId): bool
{
    if ($userId <= 0 || !accountDeletionColumnsReady($db)) {
        return false;
    }
    if (accountDeletionCancel($db, $userId, 'signed_in', true)) {
        accountDeletionCancelledMemory($userId, true);
        return true;
    }
    $st = $db->prepare('SELECT IsActive FROM tblUsers WHERE Id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $row = $st->get_result()->fetch_row();
    $st->close();
    if ($row === null || (int)$row[0] !== 1) {
        throw new \RuntimeException('No sign-in can be made for a closed account.');
    }
    return false;
}

/**
 * What this request has cancelled, so a sign-in answer can say so and the shutdown step can send the email.
 *
 * @param bool $record true = note that this person's deletion was cancelled by this request
 * @return bool whether it is noted for this person
 */
function accountDeletionCancelledMemory(int $userId, bool $record = false): bool
{
    static $noted = [];
    static $registered = false;
    if ($record) {
        $noted[$userId] = true;
        if (!$registered) {
            $registered = true;
            register_shutdown_function(static function () use (&$noted): void {
                accountDeletionSendCancelledNotices(array_keys($noted));
            });
        }
    }
    return isset($noted[$userId]);
}

/** True when a sign-in made by THIS request cancelled this person's waiting deletion. */
function accountDeletionWasCancelledHere(int $userId): bool
{
    return accountDeletionCancelledMemory($userId, false);
}

/**
 * Add `deletion_cancelled: true` to a sign-in answer, but only when this request really cancelled a waiting
 * deletion. Every other answer is byte-for-byte what it was, so native apps that decode the answer strictly
 * see no new key unless something was cancelled.
 *
 * @param array<string,mixed> $payload
 * @return array<string,mixed>
 */
function accountDeletionAnswerFlag(array $payload, int $userId): array
{
    if ($userId > 0 && accountDeletionWasCancelledHere($userId)) {
        $payload['deletion_cancelled'] = true;
    }
    return $payload;
}

/**
 * After the response has gone: tell each person whose deletion was cancelled. It READS THE STATE AGAIN first,
 * so a sign-in that was rolled back (and so did not really cancel anything) sends nothing.
 *
 * @param int[] $userIds
 */
function accountDeletionSendCancelledNotices(array $userIds): void
{
    if ($userIds === []) {
        return;
    }
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    try {
        $db = getDbMysqli();
        foreach ($userIds as $uid) {
            $uid = (int)$uid;
            $st = $db->prepare('SELECT IsActive, Email, DisplayName, DeletionDueAt FROM tblUsers WHERE Id = ?');
            $st->bind_param('i', $uid);
            $st->execute();
            $u = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$u || (int)$u['IsActive'] !== 1 || $u['DeletionDueAt'] !== null) {
                continue;
            }
            if (trim((string)$u['Email']) !== '') {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_security_notice.php';
                if (!accountSecurityCancelledNoticeClaim($db, $uid)) {
                    continue;
                }
                accountDeletionSendMail('cancelled', (string)$u['Email'], (string)$u['DisplayName']);
            }
        }
    } catch (\Throwable $e) {
        error_log('[account_deletion cancel notice] ' . $e->getMessage());
    }
}

/** Claim the reminder for an account: only if its date is unchanged and no reminder was marked. */
function accountDeletionClaimReminder(\mysqli $db, int $userId, string $dueAt): bool
{
    $st = $db->prepare(
        'UPDATE tblUsers SET DeletionReminderSentAt = UTC_TIMESTAMP()
          WHERE Id = ? AND DeletionDueAt = ? AND DeletionReminderSentAt IS NULL AND IsActive = 1'
    );
    $st->bind_param('is', $userId, $dueAt);
    $st->execute();
    $ok = $st->affected_rows === 1;
    $st->close();
    return $ok;
}

/** Give a claimed reminder back (the email failed), so the next run tries again. */
function accountDeletionReleaseReminder(\mysqli $db, int $userId, string $dueAt): void
{
    $st = $db->prepare('UPDATE tblUsers SET DeletionReminderSentAt = NULL WHERE Id = ? AND DeletionDueAt = ?');
    $st->bind_param('is', $userId, $dueAt);
    $st->execute();
    $st->close();
}

/* ---- the last global administrator guard ---- */

/** Take the shared lock that keeps two requests from removing the last two global administrators. */
function accountDeletionAdminLockAcquire(\mysqli $db, int $waitSeconds = 5): bool
{
    $name = ACCOUNT_DELETION_ADMIN_LOCK;
    $st = $db->prepare('SELECT GET_LOCK(?, ?)');
    $st->bind_param('si', $name, $waitSeconds);
    $st->execute();
    $got = (int)($st->get_result()->fetch_row()[0] ?? 0) === 1;
    $st->close();
    return $got;
}

function accountDeletionAdminLockRelease(\mysqli $db): void
{
    try {
        $name = ACCOUNT_DELETION_ADMIN_LOCK;
        $st = $db->prepare('SELECT RELEASE_LOCK(?)');
        $st->bind_param('s', $name);
        $st->execute();
        $st->get_result()?->free();
        $st->close();
    } catch (\Throwable $_e) { /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */ /* the lock goes when the connection closes */ }
}

/**
 * Is there ANOTHER active global administrator with no deletion waiting? Without one, this person may not
 * leave. Administrators who are themselves waiting do not count.
 */
function accountDeletionOtherAdminAvailable(\mysqli $db, int $userId): bool
{
    $waiting = accountDeletionColumnsReady($db) ? ' AND DeletionDueAt IS NULL' : '';
    $st = $db->prepare("SELECT COUNT(*) FROM tblUsers WHERE Role = 'global_admin' AND IsActive = 1 AND Id <> ?" . $waiting);
    $st->bind_param('i', $userId);
    $st->execute();
    $n = (int)($st->get_result()->fetch_row()[0] ?? 0);
    $st->close();
    return $n > 0;
}

/* ---- the words people read ---- */

/** "23 January 2027" from a UTC "Y-m-d H:i:s" text. */
function accountDeletionDateWords(string $dueAtUtc): string
{
    $ts = strtotime($dueAtUtc . ' UTC');
    return $ts === false ? '' : gmdate('j F Y', $ts);
}

/**
 * Send one of the deletion emails. Best effort: returns whether it was handed to the email service. The
 * reminder carries no sign-in link, on purpose.
 *
 * @param string $kind 'reminder' | 'cancelled' | 'done'
 * @param string $via  'signin' (the default) or 'admin': who cancelled, for the 'cancelled' wording
 */
function accountDeletionSendMail(string $kind, string $to, string $displayName, string $dueAtUtc = '', string $via = 'signin'): bool
{
    $to = trim($to);
    if (!in_array($kind, ['reminder', 'cancelled', 'done'], true) || $to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'EmailService.php';
        if (!EmailService::isConfigured()) {
            return false;
        }
        $res = EmailService::sendTemplate('account-deletion-' . $kind, $to, [
            'displayName' => $displayName,
            'dueDate'     => $dueAtUtc !== '' ? accountDeletionDateWords($dueAtUtc) : '',
            'via'         => $via === 'admin' ? 'admin' : 'signin',
        ]);
        return $res->ok;
    } catch (\Throwable $e) {
        /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
        error_log('[account_deletion mail] ' . $e->getMessage());
        return false;
    }
}

/* =========================================================================
 * ASKING FOR DELETION IN 30 DAYS
 * ========================================================================= */

/**
 * Do the steps of "delete in 30 days" once the caller has proved who the person is and checked the
 * last-administrator rule. Returns a status and body so a test can call it without the web layer.
 *
 * ELI5: sign the person out everywhere FIRST. If that fails, stop: nothing has been scheduled, so nothing
 * is half done. Then, all in one unit: set the date, and throw away every emailed sign-in code, every
 * unused reset link and every waiting TV pairing code, so an old code can never quietly cancel the
 * deletion afterwards.
 *
 * Detailed: apiTokenRevokeAllForUser() opens its own transaction, so it runs OUTSIDE ours. If the process
 * stops between the two steps the person is signed out and nothing is scheduled; they simply ask again.
 * Apple's permission is NOT withdrawn here (a cancelled deletion would leave Apple sign-in broken); the
 * daily run withdraws it after erasing.
 *
 * @return array{status:int,body:array<string,mixed>,new:bool}
 */
function accountDeletionGraceFlow(\mysqli $db, int $userId): array
{
    $fail = static fn(int $status, string $reason, string $sentence): array
        => ['status' => $status, 'body' => ['error' => $sentence, 'reason' => $reason], 'new' => false];
    if ($userId <= 0 || !accountDeletionColumnsReady($db)) {
        return $fail(409, 'grace_unavailable', 'Deleting after 30 days is not available on this site right now.');
    }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_tokens.php';
        apiTokenRevokeAllForUser($db, $userId, null, 'deletion_requested');
    } catch (\Throwable $e) {
        error_log('[account_deletion grace] could not end sign-ins: ' . $e->getMessage());
        return $fail(503, 'try_again', 'Something went wrong. Nothing was changed. Please try again.');
    }
    $db->begin_transaction();
    try {
        $req = accountDeletionRequest($db, $userId);
        if ($req['dueAt'] === null) {
            $db->rollback();
            return $fail(503, 'try_again', 'Something went wrong. Nothing was changed. Please try again.');
        }
        $st = $db->prepare('DELETE FROM tblEmailLoginTokens WHERE UserId = ?');
        $st->bind_param('i', $userId);
        $st->execute();
        $st->close();
        $st = $db->prepare('DELETE FROM tblPasswordResetTokens WHERE UserId = ? AND Used = 0');
        $st->bind_param('i', $userId);
        $st->execute();
        $st->close();
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'device_code.php';
        if (authDeviceCodesTableExists($db)) {
            $st = $db->prepare('DELETE FROM tblAuthDeviceCodes WHERE UserId = ?');
            $st->bind_param('i', $userId);
            $st->execute();
            $st->close();
        }
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        error_log('[account_deletion grace] ' . $e->getMessage());
        return $fail(503, 'try_again', 'Something went wrong. Nothing was changed. Please try again.');
    }
    return [
        'status' => 200,
        'body'   => ['ok' => true, 'scheduled' => true, 'deleted' => false, 'deletionDueAt' => str_replace(' ', 'T', (string)$req['dueAt']) . 'Z'],
        'new'    => $req['new'],
    ];
}

/**
 * An administrator cancels a person's waiting 30-day deletion. The one place that does it: the admin page and
 * the API action both call this. The caller has already checked the entitlement and that the administrator
 * outranks the person.
 *
 * ELI5: stop the deletion, tell the person by notice and by email, and write down who did it and why.
 *
 * @return array{ok:bool,status:int,reason:string,cancelled:bool}
 */
function accountDeletionAdminCancel(\mysqli $db, int $targetId, int $adminId, string $reason): array
{
    $reason = trim($reason);
    if ($targetId <= 0 || mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
        return ['ok' => false, 'status' => 400, 'reason' => 'bad_request', 'cancelled' => false];
    }
    if (!accountDeletionColumnsReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_ready', 'cancelled' => false];
    }
    $st = $db->prepare('SELECT `Email`, `DisplayName`, `Username`, `DeletionDueAt` FROM tblUsers WHERE `Id` = ?');
    $st->bind_param('i', $targetId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return ['ok' => false, 'status' => 404, 'reason' => 'not_found', 'cancelled' => false];
    }
    if ($row['DeletionDueAt'] === null) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_waiting', 'cancelled' => false];
    }
    $done = accountDeletionCancel($db, $targetId, 'admin', true);
    if ($done) {
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'notifications.php';
            notifyUser($db, $targetId, 'account', 'Your account will not be deleted', 'An administrator cancelled the deletion you asked for. Your account stays as it is.');
        } catch (\Throwable $e) {
            error_log('[account_deletion admin cancel notice] ' . $e->getMessage());
        }
        $mail = trim((string)($row['Email'] ?? ''));
        if ($mail !== '') {
            accountDeletionSendMail('cancelled', $mail, (string)(($row['DisplayName'] ?? '') !== '' ? $row['DisplayName'] : $row['Username']), '', 'admin');
        }
        if (function_exists('logActivity')) {
            logActivity('account.deletion_cancelled_by_admin', 'user', (string)$targetId, ['reason' => $reason, 'admin' => $adminId], 'success');
        }
    }
    return ['ok' => true, 'status' => 200, 'reason' => 'ok', 'cancelled' => (bool)$done];
}

/* =========================================================================
 * THE DAILY RUN
 * ========================================================================= */

/** UTC seconds of the last successful run, or null. Reads strictly: a read failure is thrown. */
function accountDeletionLastRunTs(): ?int
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
    $v = getAppSettingStrict(ACCOUNT_DELETION_LAST_RUN_KEY, '');
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    $ts = strtotime($v . ' UTC');
    return $ts === false ? null : $ts;
}

/** Remember that a run has just finished, by the database clock. */
function accountDeletionRecordRun(\mysqli $db): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
    $r = $db->query("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')");
    $stamp = (string)($r->fetch_row()[0] ?? '');
    if ($stamp !== '') {
        setAppSetting($db, ACCOUNT_DELETION_LAST_RUN_KEY, $stamp);
    }
}

/**
 * Move every deletion that is overdue, or due within the next 7 days, to 7 days from now (the long-gap
 * guard). A date that is further away than that is left alone.
 *
 * @return int how many accounts moved
 */
function accountDeletionPushOverdue(\mysqli $db): int
{
    $days = ACCOUNT_DELETION_HOLD_DAYS;
    $st = $db->prepare(
        'UPDATE tblUsers SET DeletionDueAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), DeletionReminderSentAt = NULL
          WHERE DeletionDueAt IS NOT NULL AND DeletionDueAt < DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)'
    );
    $st->bind_param('ii', $days, $days);
    $st->execute();
    $n = $st->affected_rows;
    $st->close();
    return max(0, $n);
}

/**
 * The owner's "after restoring a backup" button: every waiting deletion moves 30 days from now and its
 * reminder mark is cleared.
 *
 * @return int how many accounts moved
 * @throws \mysqli_sql_exception a database error is a failure, never "nothing to move"
 */
function accountDeletionPushAllBack(\mysqli $db): int
{
    if (accountDeletionColumnCount($db) !== 3) {
        return 0;
    }
    $days = ACCOUNT_DELETION_DAYS;
    $st = $db->prepare(
        'UPDATE tblUsers SET DeletionDueAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), DeletionReminderSentAt = NULL
          WHERE DeletionDueAt IS NOT NULL'
    );
    $st->bind_param('i', $days);
    $st->execute();
    $n = $st->affected_rows;
    $st->close();
    return max(0, $n);
}

/**
 * Is a restore's "in progress" note still in the database (appWeb/.sql/lib/restore-marker.php)?
 * While it is, the daily run does nothing.
 */
function accountDeletionRestoreUnfinished(\mysqli $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblRestoreInProgress'")->fetch_row()[0] > 0;
}

/**
 * Is a restore running now? It holds the database lock of this name.
 */
function accountDeletionRestoreRunning(\mysqli $db): bool
{
    return (int)($db->query("SELECT IS_FREE_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))))")->fetch_row()[0] ?? 0) !== 1;
}

/** Has a restore left its note behind, so that the daily run is held with no restore running? */
function accountDeletionRestoreHeld(\mysqli $db): bool
{
    return accountDeletionRestoreUnfinished($db) && !accountDeletionRestoreRunning($db);
}

/**
 * The "Move all waiting deletions back by 30 days" button: move them, then lift a restore's hold,
 * since the note has then done its job. It is left alone while a restore is running.
 *
 * @return array{moved:int, lifted:bool, message:string} lifted is false when the daily run is still held
 */
function accountDeletionPushBackByHand(\mysqli $db): array
{
    $moved = accountDeletionPushAllBack($db);
    $held = '';
    try {
        if (accountDeletionRestoreUnfinished($db)) {
            if (accountDeletionRestoreRunning($db)) {
                $held = 'a restore is running. Press the button again when it has finished.';
            } else {
                /* #2522: the note also holds the activity-log clean-up. Put that off first; if it
                   cannot be, this throws and the note stays. */
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log_keep.php';
                $putOff = false;
                try {
                    activityLogKeepAfterRestore($db);
                    $putOff = true;
                } catch (\Throwable $e) {
                    /* @lock-check-ignore: the activity log setting only; reads no song and grants nothing. */
                    if (songRelocateIsTransactionFatal($e)) { throw $e; }
                    error_log('[account deletion] the activity log clean-up could not be put off: ' . $e->getMessage());
                    /* The note must stay: removing it by hand would let old log lines be removed at once. */
                    $held = 'the activity log clean-up could not be put off for 24 hours. Press the button again to try again.';
                }
                if ($putOff) {
                    $db->query('DROP TABLE IF EXISTS `tblRestoreInProgress`');
                }
            }
        }
    } catch (\Throwable $e) {
        /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[account deletion] a restore\'s hold was not lifted: ' . $e->getMessage());
        $held = 'the note a restore left could not be removed. Remove the table tblRestoreInProgress in your database tool.';
    }
    $message = 'Moved ' . $moved . ' waiting deletion(s) back by 30 days.';
    if ($held !== '') {
        $message .= ' The daily deletion run is still held: ' . $held;
    }
    return ['moved' => $moved, 'lifted' => $held === '', 'message' => $message];
}

/**
 * Re-check everything about one account under its row lock, then erase it, or cancel, or hold.
 *
 * ELI5: the daily run found this account due. Before touching it, lock it, look again at everything,
 * and only then act. Anything that does not match leaves it alone.
 *
 * @return string erased | cancelled | held | skipped | failed | lock_busy (the administrator lock could not be taken)
 */
function accountDeletionPurgeOne(\mysqli $db, int $userId, ?string $expectedDue = null): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'user_status.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_lifecycle.php';
    $statusReady = userStatusColumnReady($db);
    $lockHeld = false;
    $email = '';
    $name = '';
    $due = '';
    $appleRow = null;
    try {
        /* The same lock the request path takes, so two administrators cannot both leave. */
        $lockHeld = accountDeletionAdminLockAcquire($db, 5);
        if (!$lockHeld) {
            /* Without the last-administrator lock the rule cannot be checked, so nothing is touched. */
            return 'lock_busy';
        }
        $db->begin_transaction();
        $statusSql = $statusReady ? 'Status' : "'active'";
        $st = $db->prepare(
            "SELECT Id, IsActive, $statusSql AS Status, Role, Email, DisplayName, DeletionDueAt,
                    TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', DeletionRequestedAt) AS ReqTs,
                    TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', DeletionDueAt) AS DueTs,
                    UNIX_TIMESTAMP(LastLoginAt) AS LoginTs, UNIX_TIMESTAMP() AS NowTs
               FROM tblUsers WHERE Id = ? FOR UPDATE"
        );
        $st->bind_param('i', $userId);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$u || $u['DeletionDueAt'] === null || ($expectedDue !== null && (string)$u['DeletionDueAt'] !== $expectedDue)) {
            $db->rollback();
            return 'skipped';
        }
        $st = $db->prepare('SELECT COUNT(*) FROM tblApiTokens WHERE UserId = ? AND UNIX_TIMESTAMP(ExpiresAt) > UNIX_TIMESTAMP()');
        $st->bind_param('i', $userId);
        $st->execute();
        $live = (int)($st->get_result()->fetch_row()[0] ?? 0) > 0;
        $st->close();
        $isLastAdmin = (string)$u['Role'] === 'global_admin' && !accountDeletionOtherAdminAvailable($db, $userId);

        $verdict = accountDeletionMayPurge([
            'now'               => (int)$u['NowTs'],
            'requestedAt'       => $u['ReqTs'] === null ? null : (int)$u['ReqTs'],
            'dueAt'             => $u['DueTs'] === null ? null : (int)$u['DueTs'],
            'isActive'          => (int)$u['IsActive'] === 1,
            'status'            => (string)$u['Status'],
            'hasLiveSignIn'     => $live,
            'lastLoginAt'       => $u['LoginTs'] === null ? null : (int)$u['LoginTs'],
            'isLastGlobalAdmin' => $isLastAdmin,
        ]);
        if ($verdict['action'] === 'cancel') {
            accountDeletionCancel($db, $userId, 'signed_in_again');
            $db->commit();
            return 'cancelled';
        }
        if ($verdict['action'] === 'hold') {
            $db->commit();
            return 'held';
        }
        if ($verdict['action'] !== 'erase') {
            $db->rollback();
            return 'skipped';
        }

        /* Read what is needed AFTER the erase into memory first: the row is a blank tombstone afterwards. */
        $email = trim((string)$u['Email']);
        $name  = (string)$u['DisplayName'];
        $due   = (string)$u['DeletionDueAt'];
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_reauth.php';
        if (_accountDeleteSiwaTablesReady($db)) {
            $st = $db->prepare("SELECT Subject, RefreshToken FROM tblUserAuthProviders WHERE UserId = ? AND Provider = 'apple'");
            $st->bind_param('i', $userId);
            $st->execute();
            $appleRow = $st->get_result()->fetch_assoc();
            $st->close();
        }
        accountErase($db, $userId);
        $db->commit();
    } catch (\Throwable $e) {
        /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
        try { $db->rollback(); } catch (\Throwable $_e) { /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */ /* nothing more to do */ }
        error_log('[account_deletion purge] account ' . $userId . ': ' . $e->getMessage());
        return 'failed';
    } finally {
        if ($lockHeld) {
            accountDeletionAdminLockRelease($db);
        }
    }

    /* #2491: note it outside the database, so a restore of an older backup erases it again. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_erasure_record.php';
    accountErasureRemember($db, $userId);

    /* After the commit: withdraw Apple's permission, then say it is done. Neither can undo the erasure. */
    $revoke = 'skipped_no_link';
    if ($appleRow) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'apple_revoke.php';
        $revoke = _accountDeleteRevokeApple($appleRow, 'none', []);
    }
    $mailed = $email !== '' ? accountDeletionSendMail('done', $email, $name, $due) : false;
    if (function_exists('logActivity')) {
        try {
            logActivity('account.delete', 'user', (string)$userId, ['via' => 'grace_run', 'apple_revoke' => $revoke, 'mailed' => $mailed], 'success', null);
        } catch (\Throwable $_e) { /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */ /* bookkeeping never changes the answer */ }
    }
    return 'erased';
}

/**
 * The daily run.
 *
 * ELI5: send the reminders that are due, then erase the accounts whose date has come, a few at a time.
 * If the last run was too long ago, erase nothing and give everyone more time instead.
 *
 * @param int  $limit      most accounts to handle in this run
 * @param bool $remindOnly true = send due reminders and nothing else (the fallback run)
 * @return array{busy:bool,notReady:bool,reminded:int,erased:int,cancelled:int,held:int,failed:int,gap:int}
 */
function accountDeletionRunBatch(\mysqli $db, int $limit = ACCOUNT_DELETION_BATCH, bool $remindOnly = false): array
{
    $out = ['busy' => false, 'notReady' => false, 'reminded' => 0, 'erased' => 0, 'cancelled' => 0, 'held' => 0, 'failed' => 0, 'gap' => 0];
    if (!accountDeletionColumnsReady($db)) {
        $out['notReady'] = true;
        return $out;
    }
    /* A restore that has not finished, or could not move the waiting dates back: the dates may be old. */
    if (accountDeletionRestoreUnfinished($db)) {
        $out['notReady'] = true;
        return $out;
    }
    $limit = max(1, min(ACCOUNT_DELETION_BATCH, $limit));

    $name = ACCOUNT_DELETION_RUN_LOCK;
    $st = $db->prepare('SELECT GET_LOCK(?, 0)');
    $st->bind_param('s', $name);
    $st->execute();
    $got = (int)($st->get_result()->fetch_row()[0] ?? 0) === 1;
    $st->close();
    if (!$got) {
        $out['busy'] = true;
        return $out;
    }

    try {
        $last = accountDeletionLastRunTs();
        if (accountDeletionGapExceeded($last, accountDeletionDbNow($db))) {
            if ($remindOnly) {
                return $out;
            }
            $out['gap'] = accountDeletionPushOverdue($db);
            accountDeletionRecordRun($db);
            return $out;
        }

        /* 1. Reminders: claim first, then send. A failed send gives the claim back. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'user_status.php';
        $rd = ACCOUNT_DELETION_REMINDER_DAYS;
        $st = $db->prepare(
            "SELECT Id, DisplayName, Email, DeletionDueAt FROM tblUsers
              WHERE DeletionDueAt IS NOT NULL AND DeletionReminderSentAt IS NULL AND IsActive = 1 AND Email <> ''
                AND DeletionDueAt > UTC_TIMESTAMP() AND DeletionDueAt <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)
              ORDER BY DeletionDueAt LIMIT ?"
        );
        $st->bind_param('ii', $rd, $limit);
        $st->execute();
        $rem = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        foreach ($rem as $r) {
            $uid = (int)$r['Id'];
            $dueText = (string)$r['DeletionDueAt'];
            try {
                if (!accountDeletionClaimReminder($db, $uid, $dueText)) {
                    continue;
                }
                if (accountDeletionSendMail('reminder', (string)$r['Email'], (string)$r['DisplayName'], $dueText)) {
                    $out['reminded']++;
                } else {
                    accountDeletionReleaseReminder($db, $uid, $dueText);
                }
            } catch (\Throwable $e) {
                /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
                error_log('[account_deletion reminder] account ' . $uid . ': ' . $e->getMessage());
                $out['failed']++;
            }
        }

        if ($remindOnly) {
            /* A reminders-only run never records a daily run: that mark means "the daily job ran". */
            return $out;
        }

        /* 2. Erasures. The query only picks candidates; accountDeletionPurgeOne() decides under the row lock. */
        $minDays = ACCOUNT_DELETION_DAYS;
        $statusClause = userStatusColumnReady($db) ? " AND Status = 'active'" : '';
        $st = $db->prepare(
            "SELECT Id, DeletionDueAt FROM tblUsers
              WHERE DeletionDueAt IS NOT NULL AND DeletionDueAt <= UTC_TIMESTAMP()
                AND DeletionRequestedAt <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) AND IsActive = 1" . $statusClause . '
              ORDER BY DeletionDueAt LIMIT ?'
        );
        $st->bind_param('ii', $minDays, $limit);
        $st->execute();
        $due = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        foreach ($due as $d) {
            $res = accountDeletionPurgeOne($db, (int)$d['Id'], (string)$d['DeletionDueAt']);
            switch ($res) {
                case 'erased':    $out['erased']++; break;
                case 'cancelled': $out['cancelled']++; break;
                case 'held':      $out['held']++; break;
                case 'failed':    $out['failed']++; break;
                case 'lock_busy':
                    /* The lock was not free for 5 seconds: stop here instead of waiting again for every account. */
                    $out['held']++;
                    break 2;
            }
        }
        accountDeletionRecordRun($db);
    } finally {
        try {
            $st = $db->prepare('SELECT RELEASE_LOCK(?)');
            $st->bind_param('s', $name);
            $st->execute();
            $st->get_result()?->free();
            $st->close();
        } catch (\Throwable $_e) { /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */ /* the lock goes when the connection closes */ }
    }
    return $out;
}

/**
 * The fallback run: after a page has been answered, if the daily run is over 26 hours old and the fallback
 * itself has not run in the last 26 hours, claim the turn with one settings write under its OWN key and send
 * at most ONE reminder. It never erases, never moves any date and never writes the daily run's time.
 *
 * ELI5: if the daily job ever stops, ordinary traffic keeps the reminders going, one account at a time.
 * Erasing and moving dates only ever happen in the daily run. When the daily job has been stopped for over
 * 7 days the fallback does nothing at all.
 *
 * @return array<string,mixed>|null the counts, or null when it was not due or could not claim the turn
 */
function accountDeletionFallbackRun(\mysqli $db): ?array
{
    try {
        if (!accountDeletionColumnsReady($db)) {
            return null;
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
        $last = accountDeletionLastRunTs();
        if ($last === null) {
            /* Never run: only a deliberate first run by the owner may start the clock. */
            return null;
        }
        $now = accountDeletionDbNow($db);
        if (!accountDeletionFallbackDue($last, $now) || accountDeletionGapExceeded($last, $now)) {
            return null;
        }
        $key  = ACCOUNT_DELETION_FALLBACK_KEY;
        $prevTs = null;
        $prevRaw = trim((string)getAppSettingStrict($key, ''));
        if ($prevRaw !== '') {
            $t = strtotime($prevRaw . ' UTC');
            $prevTs = $t === false ? null : $t;
        }
        if (!accountDeletionFallbackDue($prevTs, $now)) {
            return null;
        }
        /* Claim the turn: take the fallback's own row only if it is still the value we read. */
        $r = $db->query("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')");
        $stamp = (string)($r->fetch_row()[0] ?? '');
        if ($stamp === '') {
            return null;
        }
        if ($prevRaw === '') {
            $st = $db->prepare('INSERT IGNORE INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?)');
            $st->bind_param('ss', $key, $stamp);
        } else {
            $st = $db->prepare('UPDATE tblAppSettings SET SettingValue = ? WHERE SettingKey = ? AND SettingValue = ?');
            $st->bind_param('sss', $stamp, $key, $prevRaw);
        }
        $st->execute();
        $claimed = $st->affected_rows === 1;
        $st->close();
        if (!$claimed) {
            return null;
        }
        /* The fallback only sends reminders. Erasing and moving dates are left to the daily run. */
        return accountDeletionRunBatch($db, 1, true);
    } catch (\Throwable $e) {
        /* @lock-check-ignore: account deletion upkeep; reads no song and grants nothing. */
        error_log('[account_deletion fallback] ' . $e->getMessage());
        return null;
    }
}
