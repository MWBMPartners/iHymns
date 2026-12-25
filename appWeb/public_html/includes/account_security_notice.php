<?php

declare(strict_types=1);

/**
 * iHymns - security emails with a "This wasn't me" link (#2300, plan phase W4, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * When something important on an account changes (password, email address, username, a request to
 * delete it) we email the person. The email has a "This wasn't me" button. Pressing it (on a page,
 * never by just opening the link) signs everything out, puts the old email address back if that was
 * the change, cancels a waiting deletion, and emails a fresh "choose a new password" link.
 * This is the ONE place that makes those emails and handles that button.
 *
 * Detailed
 * --------
 *  - accountSecurityNotify()   best effort, never throws, never blocks or undoes the change.
 *  - accountSecurityReport()   the button. Single use (claimed with one UPDATE), 7 days, hashed.
 *  - Mail scanners open links by themselves, so the link only opens a page (`/account-security`);
 *    nothing changes until the button on that page POSTs `account_security_report`.
 *  - The link is built from appCanonicalHost(), never the request's Host header.
 *  - Times in emails are UTC and say so (rule #59).
 *  - Wording is neutral everywhere (what changed, when, what the button does).
 *
 * Reasons (rule #35, branch on status + reason, never the sentence). The browser module keeps the
 * same list in js/modules/account-security.js; a guard compares the two.
 *   200 secured | 400 link_invalid | 410 link_unusable | 429 rate_limited | 503 try_again
 *
 * The three tables/columns it needs are optional: on a site that has not run the W1 migration the
 * notice is still sent, without the button.
 */

/** The changes we tell people about. A growing list, so a VARCHAR checked here (rule #20). */
const ACCOUNT_SECURITY_EVENTS = ['password_change', 'email_change', 'username_change', 'deletion_request'];
/**
 * Internal marker rows kept in the same table. They are NOT reportable events: no email carries a button
 * for them, accountSecurityReport() refuses them, and they do not count towards the hourly notice cap.
 * 'helped_reset' = the person was helped back in with a link made by someone else (see
 * includes/password_reset_admin.php); the 30-day deletion phase reads it.
 */
const ACCOUNT_SECURITY_INTERNAL_EVENTS = ['helped_reset'];
/** The answers of the report action. */
const ACCOUNT_SECURITY_REASONS = ['secured', 'link_invalid', 'link_unusable', 'rate_limited', 'try_again'];
/** How long a link works. */
const ACCOUNT_SECURITY_LINK_DAYS = 7;
/** At most this many notices per account per hour (the change itself is never refused). */
const ACCOUNT_SECURITY_MAX_PER_HOUR = 5;
/** The deletion-request email has its own allowance: this many per account in 24 hours. */
const ACCOUNT_SECURITY_DELETION_MAX_PER_DAY = 3;
/** The sign-in "deletion cancelled" email has its own allowance: this many per account in 24 hours. */
const ACCOUNT_SECURITY_CANCELLED_MAX_PER_DAY = 3;
/** The Event word of the marker row that counts one "deletion cancelled" email. It never holds a usable link. */
const ACCOUNT_SECURITY_CANCELLED_MARKER = 'deletion_cancelled';
/** Wrong or used links from one address in 15 minutes before it is slowed down. */
const ACCOUNT_SECURITY_MAX_FAILURES = 10;

function accountSecurityTokenShapeOk(string $token): bool
{
    return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
}

function accountSecurityHash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Words for one event, as plain neutral text.
 *
 * @return array{subject:string,heading:string,sentence:string}
 */
function accountSecurityNoticeWording(string $event, string $via = 'self'): array
{
    switch ($event) {
        case 'email_change':
            return [
                'subject'  => 'The email address on your iHymns account was changed',
                'heading'  => 'Your email address was changed',
                'sentence' => 'The email address on your iHymns account was changed.',
            ];
        case 'username_change':
            return [
                'subject'  => 'The username on your iHymns account was changed',
                'heading'  => 'Your username was changed',
                'sentence' => 'The username on your iHymns account was changed.',
            ];
        case 'deletion_request':
            return [
                'subject'  => 'A request to delete your iHymns account was received',
                'heading'  => 'A deletion request was received',
                'sentence' => 'A request to delete your iHymns account was received.',
            ];
        default:
            $s = $via === 'reset' ? 'Your iHymns password was reset.'
               : ($via === 'admin' ? 'Your iHymns password was changed by a site administrator.' : 'Your iHymns password was changed.');
            return [
                'subject'  => $via === 'reset' ? 'Your iHymns password was reset' : 'Your iHymns password was changed',
                'heading'  => $via === 'reset' ? 'Your password was reset' : 'Your password was changed',
                'sentence' => $s,
            ];
    }
}

function accountSecurityTableReady(\mysqli $db): bool
{
    try {
        $r = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAccountSecurityTokens' LIMIT 1"
        );
        return $r !== false && $r->fetch_row() !== null;
    } catch (\Throwable $_e) {
        return false;
    }
}

/** True when the 30-day deletion columns exist (the one check lives in the deletion core). */
function accountSecurityDeletionColumnsReady(\mysqli $db): bool
{
    require_once __DIR__ . '/account_deletion.php';
    return accountDeletionColumnsReady($db);
}

/** Fewer than the hourly cap of notices already made for this account? */
function accountSecurityNoticeAllowed(\mysqli $db, int $userId): bool
{
    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    $stmt = $db->prepare("SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE UserId = ? AND CreatedAt > ? AND Event NOT IN ('helped_reset', 'deletion_request', 'deletion_cancelled')");
    $stmt->bind_param('is', $userId, $since);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n < ACCOUNT_SECURITY_MAX_PER_HOUR;
}

/**
 * May one more deletion-request email be sent for this account? At most 3 in 24 hours, counted from the
 * rows the emails leave in the token table. Only the email is held back, never the request.
 */
function accountSecurityDeletionNoticeAllowed(\mysqli $db, int $userId): bool
{
    $since = gmdate('Y-m-d H:i:s', time() - 86400);
    $event = 'deletion_request';
    $stmt = $db->prepare('SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE UserId = ? AND CreatedAt > ? AND Event = ?');
    $stmt->bind_param('iss', $userId, $since, $event);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n < ACCOUNT_SECURITY_DELETION_MAX_PER_DAY;
}

/**
 * Claim one "deletion cancelled" email for this account: true when fewer than 3 were claimed in the last
 * 24 hours, and the claim is then recorded as a marker row (a random hash, so no link can ever match it).
 * Only the email is held back, never the cancellation. False when the table is not there or on any error.
 */
function accountSecurityCancelledNoticeClaim(\mysqli $db, int $userId): bool
{
    try {
        if (!accountSecurityTableReady($db)) {
            return true;
        }
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $event = ACCOUNT_SECURITY_CANCELLED_MARKER;
        $stmt = $db->prepare('SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE UserId = ? AND CreatedAt > ? AND Event = ?');
        $stmt->bind_param('iss', $userId, $since, $event);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        if ($n >= ACCOUNT_SECURITY_CANCELLED_MAX_PER_DAY) {
            return false;
        }
        $hash = hash('sha256', 'marker:' . bin2hex(random_bytes(16)));
        $now = gmdate('Y-m-d H:i:s');
        $exp = gmdate('Y-m-d H:i:s', time() + 86400);
        $ins = $db->prepare('INSERT INTO tblAccountSecurityTokens (TokenHash, UserId, Event, PreviousEmail, CreatedAt, ExpiresAt, UsedAt) VALUES (?, ?, ?, NULL, ?, ?, ?)');
        $ins->bind_param('sissss', $hash, $userId, $event, $now, $exp, $now);
        $ins->execute();
        $ins->close();
        return true;
    } catch (\Throwable $e) {
        error_log('[account_security cancelled allowance] ' . $e->getMessage());
        return false;
    }
}

/**
 * Make a link token. Only its sha256 is stored. Old expired rows are tidied away here.
 */
function accountSecurityMakeToken(\mysqli $db, int $userId, string $event, ?string $previousEmail = null, ?string &$expiresAtOut = null): ?string
{
    if (!in_array($event, ACCOUNT_SECURITY_EVENTS, true)) {
        return null;
    }
    $token   = bin2hex(random_bytes(32));
    $hash    = accountSecurityHash($token);
    $now     = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', time() + ACCOUNT_SECURITY_LINK_DAYS * 86400);
    if ($event === 'deletion_request' && accountSecurityDeletionColumnsReady($db)) {
        /* The button on a deletion email works until the day the account would be erased, not just 7 days. */
        $dueStmt = $db->prepare('SELECT `DeletionDueAt` FROM tblUsers WHERE `Id` = ? AND `DeletionDueAt` IS NOT NULL');
        $dueStmt->bind_param('i', $userId);
        $dueStmt->execute();
        $dueRow = $dueStmt->get_result()->fetch_row();
        $dueStmt->close();
        if ($dueRow && (string)$dueRow[0] !== '' && strtotime((string)$dueRow[0] . ' UTC') > time() + ACCOUNT_SECURITY_LINK_DAYS * 86400) {
            $expires = (string)$dueRow[0];
        }
    }
    $expiresAtOut = $expires;
    $old     = gmdate('Y-m-d H:i:s', time() - 86400);
    $del = $db->prepare('DELETE FROM tblAccountSecurityTokens WHERE ExpiresAt < ?');
    $del->bind_param('s', $old);
    $del->execute();
    $del->close();
    $prev = ($previousEmail !== null && $previousEmail !== '') ? $previousEmail : null;
    $stmt = $db->prepare(
        'INSERT INTO tblAccountSecurityTokens (TokenHash, UserId, Event, PreviousEmail, CreatedAt, ExpiresAt) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('sissss', $hash, $userId, $event, $prev, $now, $expires);
    $stmt->execute();
    $stmt->close();
    return $token;
}

function accountSecurityLink(string $token): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . appCanonicalHost() . '/account-security?token=' . rawurlencode($token);
}

/**
 * Tell the person about a change. Best effort: never throws, never blocks or undoes the change.
 *
 * @param array{oldEmail?:string,newEmail?:string,oldUsername?:string,newUsername?:string,via?:string} $ctx
 *        email_change: the notice goes to the OLD address (oldEmail). Every other event goes to the
 *        address now on the account.
 * @return bool whether an email was handed to the email service
 */
function accountSecurityNotify(int $userId, string $event, array $ctx = []): bool
{
    if (!in_array($event, ACCOUNT_SECURITY_EVENTS, true)) {
        return false;
    }
    try {
        require_once __DIR__ . '/EmailService.php';
        if (!EmailService::isConfigured()) {
            return false;
        }
        $db = getDbMysqli();
        $stmt = $db->prepare('SELECT DisplayName, Email FROM tblUsers WHERE Id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$u) {
            return false;
        }
        $to = $event === 'email_change' ? trim((string)($ctx['oldEmail'] ?? '')) : trim((string)$u['Email']);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $link = '';
        $expiresOn = '';
        if (accountSecurityTableReady($db)) {
            /* A deletion-request notice is not counted by the hourly cap; it has its own allowance below. */
            if ($event === 'deletion_request' && !accountSecurityDeletionNoticeAllowed($db, $userId)) {
                /* Its own allowance: only this email is skipped, the deletion request itself has already been made. */
                logActivity('account.security_notice', 'user', (string)$userId, ['event' => $event, 'sent' => false, 'why' => 'daily_limit'], 'failure', $userId);
                return false;
            }
            if ($event !== 'deletion_request' && !accountSecurityNoticeAllowed($db, $userId)) {
                logActivity('account.security_notice', 'user', (string)$userId, ['event' => $event, 'sent' => false, 'why' => 'hourly_limit'], 'failure', $userId);
                return false;
            }
            $tokenExpires = null;
            $token = accountSecurityMakeToken($db, $userId, $event, $event === 'email_change' ? $to : null, $tokenExpires);
            if ($token !== null) {
                $link = accountSecurityLink($token);
                if ($event === 'deletion_request' && $tokenExpires !== null) {
                    require_once __DIR__ . '/account_deletion.php';
                    $expiresOn = accountDeletionDateWords($tokenExpires);
                }
            }
        }

        $detail = '';
        if ($event === 'email_change' && (string)($ctx['newEmail'] ?? '') !== '') {
            require_once __DIR__ . '/account_profile.php';
            $detail = 'The new address is ' . accountProfileMaskEmail((string)$ctx['newEmail']) . ' and has not been confirmed yet.';
        } elseif ($event === 'username_change' && (string)($ctx['oldUsername'] ?? '') !== '' && (string)($ctx['newUsername'] ?? '') !== '') {
            $detail = 'It changed from ' . $ctx['oldUsername'] . ' to ' . $ctx['newUsername'] . '.';
        }

        $res = EmailService::sendTemplate('account-security-notice', $to, [
            'event'         => $event,
            'displayName'   => (string)$u['DisplayName'],
            'whenUtc'       => gmdate('j F Y, H:i') . ' UTC',
            'detail'        => $detail,
            'via'           => in_array(($ctx['via'] ?? 'self'), ['self', 'reset', 'admin'], true) ? (string)$ctx['via'] : 'self',
            'link'          => $link,
            'expiresInDays' => ACCOUNT_SECURITY_LINK_DAYS,
            'expiresOn'     => $expiresOn,
        ]);
        logActivity('account.security_notice', 'user', (string)$userId, ['event' => $event, 'sent' => $res->ok, 'button' => $link !== ''], $res->ok ? 'success' : 'failure', $userId);
        /* A deletion request soon after the email address changed: the previous address gets a copy too, with no
           button, so the person who used to own the address can see it. */
        if ($event === 'deletion_request' && accountSecurityTableReady($db)) {
            $pv = $db->prepare("SELECT PreviousEmail FROM tblAccountSecurityTokens WHERE UserId = ? AND Event = 'email_change' AND CreatedAt > ? AND PreviousEmail IS NOT NULL ORDER BY CreatedAt DESC LIMIT 1");
            $since = gmdate('Y-m-d H:i:s', time() - ACCOUNT_SECURITY_LINK_DAYS * 86400);
            $pv->bind_param('is', $userId, $since);
            $pv->execute();
            $pvRow = $pv->get_result()->fetch_row();
            $pv->close();
            $prevTo = trim((string)($pvRow[0] ?? ''));
            if ($prevTo !== '' && strcasecmp($prevTo, $to) !== 0 && filter_var($prevTo, FILTER_VALIDATE_EMAIL)) {
                EmailService::sendTemplate('account-security-notice', $prevTo, [
                    'event' => $event, 'displayName' => (string)$u['DisplayName'], 'whenUtc' => gmdate('j F Y, H:i') . ' UTC',
                    'detail' => '', 'via' => 'self', 'link' => '', 'expiresInDays' => ACCOUNT_SECURITY_LINK_DAYS,
                ]);
            }
        }
        return $res->ok;
    } catch (\Throwable $e) {
        error_log('[account_security notify] ' . $e->getMessage());
        return false;
    }
}

function accountSecurityRateLimited(\mysqli $db, string $clientIp): bool
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM tblLoginAttempts
          WHERE IpAddress = ? AND Success = 0 AND Username = 'account_security'
            AND AttemptedAt > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->bind_param('s', $clientIp);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n >= ACCOUNT_SECURITY_MAX_FAILURES;
}

function accountSecurityRecordFailure(\mysqli $db, string $clientIp): void
{
    try {
        loginAttemptsInsert($db, $clientIp, 'account_security', false, 'account_security');
    } catch (\Throwable $_e) {
        /* Bookkeeping must never change the answer. */
    }
}

/**
 * The "This wasn't me" button.
 *
 * @return array{ok:bool,status:int,reason:string,message:string,signedOut?:bool,emailRestored?:bool,deletionCancelled?:bool,resetLinkSent?:bool}
 */
function accountSecurityReport(\mysqli $db, string $token, string $clientIp): array
{
    $token = trim($token);
    if (!accountSecurityTokenShapeOk($token)) {
        accountSecurityRecordFailure($db, $clientIp);
        return ['ok' => false, 'status' => 400, 'reason' => 'link_invalid', 'message' => 'This link is not complete.'];
    }
    if (accountSecurityRateLimited($db, $clientIp)) {
        return ['ok' => false, 'status' => 429, 'reason' => 'rate_limited', 'message' => 'Too many tries. Please wait a little and try again.'];
    }
    if (!accountSecurityTableReady($db)) {
        return ['ok' => false, 'status' => 503, 'reason' => 'try_again', 'message' => 'This is not available right now.'];
    }

    require_once __DIR__ . '/account_lifecycle.php';
    $hash = accountSecurityHash($token);
    $now  = gmdate('Y-m-d H:i:s');

    /* Single use: ONE statement claims the link. Whoever it changes a row for owns it. */
    $claim = $db->prepare("UPDATE tblAccountSecurityTokens SET UsedAt = ? WHERE TokenHash = ? AND UsedAt IS NULL AND ExpiresAt > ? AND Event <> 'helped_reset'");
    $claim->bind_param('sss', $now, $hash, $now);
    $claim->execute();
    $claimed = $claim->affected_rows === 1;
    $claim->close();
    if (!$claimed) {
        accountSecurityRecordFailure($db, $clientIp);
        return ['ok' => false, 'status' => 410, 'reason' => 'link_unusable', 'message' => 'This link has expired or has already been used.'];
    }

    $stmt = $db->prepare('SELECT UserId, Event, PreviousEmail, CreatedAt FROM tblAccountSecurityTokens WHERE TokenHash = ?');
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $tok = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userId = (int)($tok['UserId'] ?? 0);
    $stmt = $db->prepare('SELECT Id, Username, Email, IsActive FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$tok || !$user) {
        return ['ok' => false, 'status' => 410, 'reason' => 'link_unusable', 'message' => 'This link has expired or has already been used.'];
    }
    /* An account that has already been erased cannot be secured: say so plainly, never show success. */
    if (accountEraseColumnsExist($db, 'tblUsers', ['Status'])) {
        $stS = $db->prepare('SELECT `Status` FROM tblUsers WHERE `Id` = ?');
        $stS->bind_param('i', $userId);
        $stS->execute();
        $statusRow = $stS->get_result()->fetch_row();
        $stS->close();
        if ((string)($statusRow[0] ?? '') === 'deleted') {
            return ['ok' => false, 'status' => 410, 'reason' => 'link_unusable', 'message' => 'This account has already been deleted, so there is nothing left to secure.'];
        }
    }

    $out = ['ok' => true, 'status' => 200, 'reason' => 'secured', 'message' => 'Your account is secured.',
            'signedOut' => false, 'emailRestored' => false, 'deletionCancelled' => false, 'resetLinkSent' => false];
    try {
        /* 1. End every sign-in (the ONE door, rule #55), then the other waiting links. */
        require_once __DIR__ . '/api_tokens.php';
        require_once __DIR__ . '/apns.php';
        apiTokenRevokeAllForUser($db, $userId, null, 'security_report', apnsPerSessionHere());
        $out['signedOut'] = true;
        $stmt = $db->prepare('DELETE FROM tblEmailLoginTokens WHERE UserId = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();

        /* 2. Put the old email back, only when this was the latest address change and nobody else uses it now. */
        $resetTo = '';
        if ((string)$tok['Event'] === 'email_change') {
            $prev = trim((string)($tok['PreviousEmail'] ?? ''));
            $stmt = $db->prepare("SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE UserId = ? AND Event = 'email_change' AND CreatedAt > ?");
            $stmt->bind_param('is', $userId, $tok['CreatedAt']);
            $stmt->execute();
            $newer = (int)($stmt->get_result()->fetch_row()[0] ?? 0) > 0;
            $stmt->close();
            if ($prev !== '' && !$newer) {
                require_once __DIR__ . '/account_profile.php';
                $r = accountProfileRestoreEmail($db, $userId, $prev);
                if ($r['ok']) {
                    $out['emailRestored'] = true;
                    $resetTo = $prev;
                }
            }
        } else {
            $resetTo = trim((string)$user['Email']);
        }

        /* 3. Cancel a waiting deletion, whatever the event was: somebody who changes a password first and asks for
              deletion second must not get the last word. The one cancel in the 30-day deletion core does it. */
        require_once __DIR__ . '/account_deletion.php';
        if (accountDeletionCancel($db, $userId, 'security_report')) {
            $out['deletionCancelled'] = true;
        }

        /* 4. A fresh "choose a new password" link, only to an address we are sure belongs to the person. */
        if ($resetTo !== '' && (int)$user['IsActive'] === 1) {
            require_once __DIR__ . '/EmailService.php';
            require_once dirname(__DIR__) . '/manage/includes/auth.php';
            if (EmailService::isConfigured()) {
                $reset = generatePasswordResetToken((string)$user['Username']);
                if ($reset !== null) {
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $send = EmailService::sendTemplate('password-reset', $resetTo, [
                        'link'         => $scheme . '://' . appCanonicalHost() . '/login?reset_token=' . rawurlencode((string)$reset['token']),
                        'expiresInMin' => 60,
                        'username'     => (string)$user['Username'],
                    ]);
                    $out['resetLinkSent'] = $send->ok;
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('[account_security report] ' . $e->getMessage());
        /* Give the link back so the person can press the button again. */
        $rel = $db->prepare('UPDATE tblAccountSecurityTokens SET UsedAt = NULL WHERE TokenHash = ?');
        $rel->bind_param('s', $hash);
        $rel->execute();
        $rel->close();
        return ['ok' => false, 'status' => 503, 'reason' => 'try_again', 'message' => 'Something went wrong. Please try again.'];
    }

    logActivity('account.security_report', 'user', (string)$userId, [
        'event' => (string)$tok['Event'], 'email_restored' => $out['emailRestored'],
        'deletion_cancelled' => $out['deletionCancelled'], 'reset_link_sent' => $out['resetLinkSent'],
    ], 'success', $userId);
    return $out;
}
