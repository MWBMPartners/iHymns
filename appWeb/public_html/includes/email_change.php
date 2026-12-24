<?php

declare(strict_types=1);

/**
 * iHymns — Changing the email address on an account
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: an email address is one of the ways into an account, so changing it is
 * treated like changing a password: you confirm it is you, the new address has
 * to be verified, and the old address is told about it.
 *
 * The ONE place an existing account's address is changed. Self-service
 * (`auth_update_profile` in api.php) and the admin paths
 * (`updateUserProfile()` in manage/includes/auth.php) both come through here,
 * so the rules cannot drift apart:
 *
 *   - no two accounts may be given the same address by a change;
 *   - a changed address is stored unverified;
 *   - codes and links issued before the change stop working;
 *   - a verification message goes to the new address (the existing
 *     email-verification flow) and a notice goes to the old one.
 *
 * Re-confirming who is asking is for the self-service caller only; an admin
 * editing somebody else is authorised by the admin gate instead.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'EmailService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR
    . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
/* appCanonicalHost() — the allow-listed host used in emailed links. */
if (!function_exists('appCanonicalHost')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
}

/** The message used when another account has the address (same wording as sign-up). */
const EMAIL_CHANGE_IN_USE_MESSAGE = 'That email address is already registered.';

/**
 * Is `$requested` a different address from `$current`?
 *
 * Letter case and surrounding spaces do not make a new address: the column is
 * compared case-insensitively everywhere else.
 */
function emailChangeIsNewAddress(string $current, string $requested): bool
{
    return mb_strtolower(trim($current)) !== mb_strtolower(trim($requested));
}

/**
 * How can this account confirm a change?
 *
 * @return string 'password'    the account has a password, and that is what is asked for
 *                'email_code'  no password; a sign-in code can be sent to the CURRENT address
 *                'apple'       no password and no usable code; a fresh Sign in with Apple
 *                'none'        no password, no address and no linked provider, so there
 *                              is nothing to confirm against
 *                'unavailable' none of the above can be completed; an admin has to help
 */
function emailChangeConfirmMethod(
    \mysqli $db,
    int $userId,
    string $passwordHash,
    string $currentEmail,
    bool $hasAppleLink
): string {
    if ($passwordHash !== '') {
        return 'password';
    }
    /* A sign-in code is only issued for a verified address that belongs to
       exactly one account, so offer it only when one would really arrive. */
    if ($currentEmail !== ''
        && EmailService::isConfigured()
        && resolveVerifiedAccountByEmail($db, $currentEmail) === $userId) {
        return 'email_code';
    }
    if ($hasAppleLink) {
        return 'apple';
    }
    return $currentEmail === '' ? 'none' : 'unavailable';
}

/**
 * Make every outstanding code and link for this account stop working.
 *
 * Also retires sign-in codes already sent to the old or new address before the
 * account moved, including ones requested when no account had that address.
 */
function emailChangeDiscardPending(\mysqli $db, int $userId, string $oldEmail, string $newEmail): void
{
    /* Email verification arrives with a migration, so look before writing. */
    $probe = $db->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEmailVerificationTokens' LIMIT 1"
    );
    $hasVerifyTable = $probe->fetch_row() !== null;
    $probe->close();
    if ($hasVerifyTable) {
        $stmt = $db->prepare('DELETE FROM tblEmailVerificationTokens WHERE UserId = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }

    $stmt = $db->prepare('DELETE FROM tblPasswordResetTokens WHERE UserId = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();

    /* '' is not an address; bind something that can never match a row. */
    $old = $oldEmail !== '' ? $oldEmail : null;
    $new = $newEmail !== '' ? $newEmail : null;
    $stmt = $db->prepare(
        'UPDATE tblEmailLoginTokens SET Used = 1
          WHERE Used = 0 AND (UserId = ? OR Email = ? OR Email = ?)'
    );
    $stmt->bind_param('iss', $userId, $old, $new);
    $stmt->execute();
    $stmt->close();
}

/**
 * Store a new address (and the display name sent with it) in one transaction.
 *
 * `$newEmail` may be '' to remove the address. Nothing is mailed here; call
 * emailChangeSendMessages() afterwards, outside the transaction.
 *
 * @return array{ok:bool, oldEmail:string} ok = false when another account has
 *         the address; nothing is changed in that case.
 */
function emailChangeApply(\mysqli $db, int $userId, string $newEmail, string $displayName): array
{
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT Email FROM tblUsers WHERE Id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($row === null) {
            throw new \RuntimeException('emailChangeApply: no such user');
        }
        $oldEmail = (string)$row[0];

        if ($newEmail !== '') {
            /* FOR UPDATE so two changes to the same address queue up: there is
               no UNIQUE key on Email to catch the second one. */
            $stmt = $db->prepare('SELECT Id FROM tblUsers WHERE Email = ? AND Id <> ? LIMIT 1 FOR UPDATE');
            $stmt->bind_param('si', $newEmail, $userId);
            $stmt->execute();
            $taken = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if ($taken) {
                $db->rollback();
                return ['ok' => false, 'oldEmail' => $oldEmail];
            }
        }

        $stmt = $db->prepare(
            'UPDATE tblUsers SET DisplayName = ?, Email = ?, EmailVerified = 0,
                    UpdatedAt = CURRENT_TIMESTAMP
              WHERE Id = ?'
        );
        $stmt->bind_param('ssi', $displayName, $newEmail, $userId);
        $stmt->execute();
        $stmt->close();

        emailChangeDiscardPending($db, $userId, $oldEmail, $newEmail);

        $db->commit();
        return ['ok' => true, 'oldEmail' => $oldEmail];
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_ignore) { /* best-effort */ }
        throw $e;
    }
}

/** "jane@example.org" → "j***@example.org", for the notice to the old address. */
function emailChangeMask(string $email): string
{
    $at = strrpos($email, '@');
    if ($at === false || $at === 0) {
        return '';
    }
    return mb_substr($email, 0, 1) . '***' . substr($email, $at);
}

/**
 * Send the verification message to the new address and the notice to the old.
 *
 * Best-effort: the change is already saved, so a mail problem is reported in
 * the return value and never thrown.
 *
 * @return bool True when the verification message was accepted for delivery.
 */
function emailChangeSendMessages(int $userId, string $oldEmail, string $newEmail, string $displayName): bool
{
    if (!EmailService::isConfigured()) {
        return false;
    }

    $sent = false;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base   = $scheme . '://' . appCanonicalHost();

    if ($newEmail !== '') {
        try {
            $verify = generateEmailVerificationToken($userId);
            if ($verify !== null) {
                $result = EmailService::sendTemplate('email-verification', $newEmail, [
                    'link'         => $base . '/login?verify_token=' . rawurlencode((string)$verify['token']),
                    'expiresInMin' => 1440,
                    'displayName'  => $displayName,
                    'isChange'     => true,
                ]);
                $sent = $result->ok;
            }
        } catch (\Throwable $e) {
            error_log('[email_change] verification message failed: ' . $e->getMessage());
        }
    }

    if ($oldEmail !== '') {
        try {
            EmailService::sendTemplate('email-changed', $oldEmail, [
                'displayName' => $displayName,
                'newEmail'    => emailChangeMask($newEmail),
            ]);
        } catch (\Throwable $e) {
            error_log('[email_change] notice to previous address failed: ' . $e->getMessage());
        }
    }

    return $sent;
}
