<?php

declare(strict_types=1);

/**
 * iHymns - changing the name and email address on an account (#2300, plan phase W0, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * This is the ONE place that changes a person's name or email address. The website's account
 * page, the older admin page and the admin API all call it, so the rules cannot differ between
 * them. Changing only the name asks for nothing. Changing the email address:
 *   - asks for the current password again (or an emailed code, or Apple sign-in);
 *   - is refused if another account already uses that address;
 *   - makes the new address "not confirmed yet" until its link is opened;
 *   - cancels any confirm / reset / sign-in-code links that were waiting;
 *   - is written to the activity log (with the address partly hidden).
 *
 * Detailed
 * --------
 *  - accountProfileEmailChanged()   pure: did the address really change (case and spaces ignored)?
 *  - accountProfileDecide()         pure: the rules, as a status + a machine `reason` word (rule #35).
 *  - accountProfileMaskEmail()      pure: `a***@example.com` for the log.
 *  - accountProfileApply()          the one write path. `tblUsers.Email` is not UNIQUE, so the check
 *                                   and the write happen under a named lock on the address.
 *  - accountProfileRestoreEmail()   puts an earlier address back (the W4 "This wasn't me" button).
 *  - accountProfileSendChangeEmails()  best effort: confirm link to the new address, notice to the old
 *                                   (the notice itself is made by includes/account_security_notice.php).
 *  - accountProfileRateLimited() / accountProfileRecordFailure()  attempt limit for wrong proofs.
 *
 * Who proves what: the person changing their own account passes `reauth` (a callable that returns
 * the same array shape as `_accountDeleteReauth()` in api.php: one shared identity check, not a
 * copy). An administrator changing someone else's account passes `reauth = null`; every other rule
 * still applies.
 */

/**
 * Did the address change? Compared without case or surrounding spaces.
 */
function accountProfileEmailChanged(string $old, string $new): bool
{
    return mb_strtolower(trim($old)) !== mb_strtolower(trim($new));
}

/**
 * Partly hidden address for the activity log: first letter, stars, then the domain.
 */
function accountProfileMaskEmail(string $email): string
{
    $email = trim($email);
    if ($email === '') {
        return '';
    }
    $at = strrpos($email, '@');
    if ($at === false || $at < 1) {
        return '***';
    }
    return mb_substr($email, 0, 1) . '***' . substr($email, $at);
}

/**
 * The rules, with no database. Returns ['ok' => bool, 'status' => int, 'reason' => string].
 *
 * @param array{
 *   emailChanged: bool, newEmail: string, usedByOther: bool,
 *   proofRequired: bool, proofOk: bool, lastSignInMethod: bool
 * } $in
 */
function accountProfileDecide(array $in): array
{
    if (!$in['emailChanged']) {
        return ['ok' => true, 'status' => 200, 'reason' => 'name_only'];
    }
    $new = (string)$in['newEmail'];
    if ($new !== '' && !filter_var($new, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'status' => 400, 'reason' => 'invalid_email'];
    }
    if ($in['proofRequired'] && !$in['proofOk']) {
        return ['ok' => false, 'status' => 401, 'reason' => 'reauth_required'];
    }
    if ($new === '' && $in['lastSignInMethod']) {
        return ['ok' => false, 'status' => 409, 'reason' => 'last_sign_in_method'];
    }
    if ($new !== '' && $in['usedByOther']) {
        return ['ok' => false, 'status' => 409, 'reason' => 'email_in_use'];
    }
    return ['ok' => true, 'status' => 200, 'reason' => 'email_changed'];
}

/**
 * The attempt limit: too many wrong proofs from one address in 15 minutes.
 */
function accountProfileRateLimited(\mysqli $db, string $clientIp): bool
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM tblLoginAttempts
          WHERE IpAddress = ? AND Success = 0 AND Username = 'account_profile'
            AND AttemptedAt > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->bind_param('s', $clientIp);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return (int)($row[0] ?? 0) >= 10;
}

function accountProfileRecordFailure(\mysqli $db, string $clientIp, int $userId, string $reason): void
{
    try {
        loginAttemptsInsert($db, $clientIp, 'account_profile', false, 'account_profile');
    } catch (\Throwable $_e) {
        /* Bookkeeping must never block the (already failing) answer. */
    }
    logActivity('user.profile_edit', 'user', (string)$userId, ['reason' => $reason], 'failure');
}

/**
 * The one write path for display name + email.
 *
 * @param array{reauth?: ?callable, actorId?: int} $opts
 *        reauth: callable(): array{ok:bool,status?:int,message?:string,reason?:string,recordFailure?:bool}
 *                or null when an administrator is editing someone else.
 * @return array{ok:bool,status:int,reason:string,message?:string,emailChanged?:bool,oldEmail?:string,newEmail?:string,recordFailure?:bool}
 */
function accountProfileApply(\mysqli $db, int $userId, string $displayName, ?string $email, array $opts = []): array
{
    $displayName = trim($displayName);

    $stmt = $db->prepare('SELECT DisplayName, Email, PasswordHash FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $before = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$before) {
        return ['ok' => false, 'status' => 404, 'reason' => 'not_found'];
    }
    $oldEmail = (string)$before['Email'];
    /* A caller that sends no email at all means "leave it alone". */
    $newEmail = $email === null ? $oldEmail : trim($email);
    $changed  = accountProfileEmailChanged($oldEmail, $newEmail);

    /* Name only: nothing to prove, and an account that shares an address can still rename. */
    if (!$changed) {
        $stmt = $db->prepare('UPDATE tblUsers SET DisplayName = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
        $stmt->bind_param('si', $displayName, $userId);
        $stmt->execute();
        $stmt->close();
        if ((string)$before['DisplayName'] !== $displayName) {
            logActivity('user.profile_edit', 'user', (string)$userId, ['fields' => ['DisplayName']]);
        }
        return ['ok' => true, 'status' => 200, 'reason' => 'name_only', 'emailChanged' => false];
    }

    if ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'status' => 400, 'reason' => 'invalid_email'];
    }

    /* The current-password check (or emailed code / Apple sign-in) comes BEFORE anything is learned
       about other accounts, so a wrong proof is refused with the same answer whatever the new address is. */
    $reauth = $opts['reauth'] ?? null;
    $proofRequired = is_callable($reauth);
    $proofOk = false;
    if ($proofRequired) {
        $r = $reauth();
        if (($r['ok'] ?? false) !== true) {
            return [
                'ok' => false, 'status' => (int)($r['status'] ?? 401),
                'reason' => (string)($r['reason'] ?? 'reauth_required'),
                'message' => (string)($r['message'] ?? 'Current password needed.'),
                'recordFailure' => (bool)($r['recordFailure'] ?? false),
            ];
        }
        $proofOk = true;
    }

    $lock = 'ihymns_email_' . substr(sha1(mb_strtolower($newEmail)), 0, 32);
    $locked = false;
    try {
        $lk = $db->prepare('SELECT GET_LOCK(?, 5)');
        $lk->bind_param('s', $lock);
        $lk->execute();
        $locked = ((int)($lk->get_result()->fetch_row()[0] ?? 0)) === 1;
        $lk->close();
        if (!$locked) {
            return ['ok' => false, 'status' => 503, 'reason' => 'try_again'];
        }

        $usedByOther = false;
        if ($newEmail !== '') {
            $stmt = $db->prepare('SELECT 1 FROM tblUsers WHERE LOWER(Email) = LOWER(?) AND Id <> ? LIMIT 1');
            $stmt->bind_param('si', $newEmail, $userId);
            $stmt->execute();
            $usedByOther = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
        }

        $hasApple = false;
        try {
            $stmt = $db->prepare("SELECT 1 FROM tblUserAuthProviders WHERE UserId = ? AND Provider = 'apple' LIMIT 1");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $hasApple = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
        } catch (\Throwable $_e) {
            /* Table not present on an un-migrated install: no Apple link. */
        }
        $lastMethod = ((string)$before['PasswordHash'] === '') && !$hasApple;

        $d = accountProfileDecide([
            'emailChanged' => true, 'newEmail' => $newEmail, 'usedByOther' => $usedByOther,
            'proofRequired' => $proofRequired, 'proofOk' => $proofOk,
            'lastSignInMethod' => $lastMethod,
        ]);
        if (!$d['ok']) {
            return ['ok' => false, 'status' => $d['status'], 'reason' => $d['reason']];
        }

        $db->begin_transaction();
        try {
            /* The new address is never confirmed: Email and EmailVerified change in ONE statement. */
            $stmt = $db->prepare(
                'UPDATE tblUsers SET DisplayName = ?, Email = ?, EmailVerified = 0, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?'
            );
            $stmt->bind_param('ssi', $displayName, $newEmail, $userId);
            $stmt->execute();
            $stmt->close();

            accountProfileCancelWaitingLinks($db, $userId, $oldEmail);
            /* D-049 (#2300 W10): a changed address starts the 7 days in which only the 30-day deletion is offered. */
            require_once __DIR__ . '/password_reset_admin.php';
            resetHelpWriteMarker($db, $userId);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    } finally {
        if ($locked) {
            $ul = $db->prepare('SELECT RELEASE_LOCK(?)');
            $ul->bind_param('s', $lock);
            $ul->execute();
            $ul->close();
        }
    }

    logActivity('user.profile_edit', 'user', (string)$userId, [
        'fields' => ['Email'],
        'before' => ['email' => accountProfileMaskEmail($oldEmail)],
        'after'  => ['email' => accountProfileMaskEmail($newEmail), 'confirmed' => false],
        'actor'  => (int)($opts['actorId'] ?? $userId),
    ]);

    return [
        'ok' => true, 'status' => 200, 'reason' => 'email_changed',
        'emailChanged' => true, 'oldEmail' => $oldEmail, 'newEmail' => $newEmail,
    ];
}

/**
 * Cancel the confirm, reset and emailed-sign-in-code links that were waiting for an account (and
 * any emailed code waiting for the old address). Used by every address change and by putting an
 * address back.
 */
function accountProfileCancelWaitingLinks(\mysqli $db, int $userId, string $oldEmail): void
{
    foreach ([
        'DELETE FROM tblEmailVerificationTokens WHERE UserId = ?',
        'DELETE FROM tblPasswordResetTokens WHERE UserId = ?',
        'DELETE FROM tblEmailLoginTokens WHERE UserId = ?',
    ] as $sql) {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
    if ($oldEmail !== '') {
        $stmt = $db->prepare('DELETE FROM tblEmailLoginTokens WHERE LOWER(Email) = LOWER(?)');
        $stmt->bind_param('s', $oldEmail);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Put an earlier address back (the "This wasn't me" button, W4). It follows the same rules as a
 * change: a named lock, refused when another account now uses the address, always unconfirmed, the
 * waiting links cancelled, logged with the address partly hidden. Needs no password: the person
 * proved it by holding the emailed link.
 *
 * @return array{ok:bool,reason:string}
 */
function accountProfileRestoreEmail(\mysqli $db, int $userId, string $previousEmail): array
{
    $previousEmail = trim($previousEmail);
    if ($previousEmail === '' || !filter_var($previousEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_email'];
    }
    $stmt = $db->prepare('SELECT Email FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['ok' => false, 'reason' => 'not_found'];
    }
    $current = (string)$row['Email'];
    if (!accountProfileEmailChanged($current, $previousEmail)) {
        return ['ok' => true, 'reason' => 'already_set'];
    }
    $lock = 'ihymns_email_' . substr(sha1(mb_strtolower($previousEmail)), 0, 32);
    $locked = false;
    try {
        $lk = $db->prepare('SELECT GET_LOCK(?, 5)');
        $lk->bind_param('s', $lock);
        $lk->execute();
        $locked = ((int)($lk->get_result()->fetch_row()[0] ?? 0)) === 1;
        $lk->close();
        if (!$locked) {
            return ['ok' => false, 'reason' => 'try_again'];
        }
        $stmt = $db->prepare('SELECT 1 FROM tblUsers WHERE LOWER(Email) = LOWER(?) AND Id <> ? LIMIT 1');
        $stmt->bind_param('si', $previousEmail, $userId);
        $stmt->execute();
        $used = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($used) {
            return ['ok' => false, 'reason' => 'email_in_use'];
        }
        $db->begin_transaction();
        try {
            $stmt = $db->prepare('UPDATE tblUsers SET Email = ?, EmailVerified = 0, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
            $stmt->bind_param('si', $previousEmail, $userId);
            $stmt->execute();
            $stmt->close();
            accountProfileCancelWaitingLinks($db, $userId, $current);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    } finally {
        if ($locked) {
            $ul = $db->prepare('SELECT RELEASE_LOCK(?)');
            $ul->bind_param('s', $lock);
            $ul->execute();
            $ul->close();
        }
    }
    logActivity('user.profile_edit', 'user', (string)$userId, [
        'fields' => ['Email'],
        'before' => ['email' => accountProfileMaskEmail($current)],
        'after'  => ['email' => accountProfileMaskEmail($previousEmail), 'confirmed' => false],
        'why'    => 'security_report',
    ]);
    return ['ok' => true, 'reason' => 'restored'];
}

/**
 * After a changed address: a confirm link to the NEW address and a notice to the OLD one.
 * Best effort; never throws. Returns whether the confirm email went out.
 */
function accountProfileSendChangeEmails(int $userId, string $displayName, string $oldEmail, string $newEmail): bool
{
    $sent = false;
    try {
        require_once __DIR__ . '/EmailService.php';
        if (!EmailService::isConfigured()) {
            return false;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = appCanonicalHost();
        if ($newEmail !== '') {
            $v = generateEmailVerificationToken($userId);
            if ($v !== null) {
                $link = $scheme . '://' . $host . '/login?verify_token=' . rawurlencode((string)$v['token']);
                $sent = EmailService::sendTemplate('email-verification', $newEmail, [
                    'link' => $link, 'expiresInMin' => 1440, 'displayName' => $displayName,
                ])->ok;
            }
        }
        if ($oldEmail !== '') {
            /* The notice to the OLD address, with the "This wasn't me" button (W4). */
            require_once __DIR__ . '/account_security_notice.php';
            accountSecurityNotify($userId, 'email_change', ['oldEmail' => $oldEmail, 'newEmail' => $newEmail]);
        }
    } catch (\Throwable $e) {
        error_log('[account_profile mail] ' . $e->getMessage());
    }
    return $sent;
}
