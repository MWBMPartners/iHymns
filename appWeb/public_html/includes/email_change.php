<?php

declare(strict_types=1);

/**
 * iHymns — Changing and confirming the email address on an account
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: an email address is one of the ways into an account. When you ask to
 * change it, your account keeps the old one until you open the link sent to the
 * new one, while signed in, and press the button.
 *
 * The ONE place an existing account's address is changed. Self-service
 * (`auth_update_profile` and `auth_verify_email` in api.php) and the admin paths
 * (`updateUserProfile()` in manage/includes/auth.php) both come through here.
 *
 *   - Self-service: the new address is held on a row in
 *     tblEmailVerificationTokens (its Email column). tblUsers is not touched
 *     until the link is confirmed by the signed-in owner of the account.
 *   - Admin edits of somebody else apply at once, stored unverified.
 *   - No change gives two accounts the same address.
 *   - When an address does move, codes and links issued before stop working.
 *
 * TWO KINDS OF LINK share the table, told apart by how the token is hashed, so
 * no column is added. A sign-up link is stored as sha256(token) and only ever
 * marks the address already on the account. A "confirm" link is stored as
 * emailConfirmHash(token), needs a signed-in click, and may move the account.
 * Code that only knows the first kind cannot find the second.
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
 * Letter case and surrounding spaces do not make a new address.
 */
function emailChangeIsNewAddress(string $current, string $requested): bool
{
    return mb_strtolower(trim($current)) !== mb_strtolower(trim($requested));
}

/** The token table arrives with a migration, so it may not be there yet. */
function emailVerificationTableExists(\mysqli $db): bool
{
    $probe = $db->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEmailVerificationTokens' LIMIT 1"
    );
    $exists = $probe->fetch_row() !== null;
    $probe->close();
    return $exists;
}

/** How a "confirm" link's token is stored. See the file header. */
function emailConfirmHash(string $token): string
{
    return hash('sha256', 'email-confirm:' . $token);
}

/**
 * Run a transaction again when the database picked it as a deadlock victim.
 *
 * Two accounts taking the same address at once lock the same gap in the Email
 * index; one is rolled back, and on the second go it sees the other's row.
 */
function emailDbRetry(\mysqli $db, callable $work): mixed
{
    for ($attempt = 1; ; $attempt++) {
        $db->begin_transaction();
        try {
            $result = $work();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_ignore) { /* best-effort */ }
            $retryable = $e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1205, 1213], true);
            if (!$retryable || $attempt >= 4) {
                throw $e;
            }
        }
    }
}

/**
 * How can this account confirm a change?
 *
 * A linked sign-in provider is deliberately not one of the ways.
 *
 * @return string 'password'    the account has a password, and that is what is asked for
 *                'email_code'  no password; a sign-in code can be sent to the CURRENT address
 *                'none'        no password, no address and no linked provider, so there
 *                              is nothing to confirm against
 *                'unavailable' none of the above can be completed; an admin has to help
 */
function emailChangeConfirmMethod(
    \mysqli $db,
    int $userId,
    string $passwordHash,
    string $currentEmail,
    bool $hasProviderLink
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
    return $currentEmail === '' && !$hasProviderLink ? 'none' : 'unavailable';
}

/**
 * Does another account have this address? `$lock` keeps the answer true until
 * the surrounding transaction ends.
 */
function emailChangeAddressTaken(\mysqli $db, string $email, int $userId, bool $lock = false): bool
{
    $stmt = $db->prepare('SELECT Id FROM tblUsers WHERE Email = ? AND Id <> ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('si', $email, $userId);
    $stmt->execute();
    $taken = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $taken;
}

/** Drop the account's unused links (used rows stay: they show what was proven). */
function emailDiscardUnusedLinks(\mysqli $db, int $userId): void
{
    if (!emailVerificationTableExists($db)) {
        return;
    }
    $stmt = $db->prepare('DELETE FROM tblEmailVerificationTokens WHERE UserId = ? AND Used = 0');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

/** Cancel a requested change that has not been confirmed (e.g. on a new password). */
function emailChangeCancelPending(\mysqli $db, int $userId): void
{
    if (!emailVerificationTableExists($db)) {
        return;
    }
    $stmt = $db->prepare(
        'DELETE t FROM tblEmailVerificationTokens t
           JOIN tblUsers u ON u.Id = t.UserId
          WHERE t.UserId = ? AND t.Used = 0 AND t.Email <> u.Email'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Make every outstanding code and link for this account stop working.
 *
 * Also retires sign-in codes already sent to the old or new address before the
 * account moved, including ones requested when no account had that address.
 */
function emailChangeDiscardPending(\mysqli $db, int $userId, string $oldEmail, string $newEmail): void
{
    emailDiscardUnusedLinks($db, $userId);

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
 * Change an address NOW, stored unverified: admin edits and removal ('').
 * Nothing is mailed here.
 *
 * @return array{ok:bool, oldEmail:string} ok = false when another account has
 *         the address; nothing is changed in that case.
 */
function emailChangeApply(\mysqli $db, int $userId, string $newEmail, string $displayName): array
{
    return emailDbRetry($db, static function () use ($db, $userId, $newEmail, $displayName): array {
        $stmt = $db->prepare('SELECT Email FROM tblUsers WHERE Id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($row === null) {
            throw new \RuntimeException('emailChangeApply: no such user');
        }
        $oldEmail = (string)$row[0];

        if ($newEmail !== '' && emailChangeAddressTaken($db, $newEmail, $userId, true)) {
            return ['ok' => false, 'oldEmail' => $oldEmail];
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

        return ['ok' => true, 'oldEmail' => $oldEmail];
    });
}

/**
 * Issue a "confirm" link for `$email`: a requested new address, or the current
 * one when it is being verified again. Replaces the account's unused links.
 * The caller checks that the table exists.
 *
 * @return string the raw token, which only ever goes into the message to `$email`
 */
function emailConfirmIssue(\mysqli $db, int $userId, string $email): string
{
    $token     = bin2hex(random_bytes(24));
    $tokenHash = emailConfirmHash($token);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

    emailDbRetry($db, static function () use ($db, $userId, $email, $tokenHash, $expiresAt): void {
        $stmt = $db->prepare('SELECT Id FROM tblUsers WHERE Id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->get_result()->fetch_row();
        $stmt->close();

        emailDiscardUnusedLinks($db, $userId);

        $stmt = $db->prepare(
            'INSERT INTO tblEmailVerificationTokens (TokenHash, UserId, Email, ExpiresAt) VALUES (?, ?, ?, ?)'
        );
        $stmt->bind_param('siss', $tokenHash, $userId, $email, $expiresAt);
        $stmt->execute();
        $stmt->close();
    });

    return $token;
}

/**
 * What would this "confirm" link do? Changes nothing.
 *
 * @return array{userId:int, email:string, currentEmail:string, username:string}|null
 */
function emailConfirmFind(\mysqli $db, string $token): ?array
{
    if (!emailVerificationTableExists($db)) {
        return null;
    }
    $hash = emailConfirmHash($token);
    $now  = gmdate('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'SELECT t.UserId, t.Email, u.Email AS CurrentEmail, u.Username
           FROM tblEmailVerificationTokens t
           JOIN tblUsers u ON u.Id = t.UserId
          WHERE t.TokenHash = ? AND t.ExpiresAt > ? AND t.Used = 0 AND u.IsActive = 1'
    );
    $stmt->bind_param('ss', $hash, $now);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return null;
    }
    return [
        'userId'       => (int)$row['UserId'],
        'email'        => (string)$row['Email'],
        'currentEmail' => (string)$row['CurrentEmail'],
        'username'     => (string)$row['Username'],
    ];
}

/**
 * Apply a "confirm" link for the signed-in user `$userId`: put the address the
 * link was issued for on the account and mark it verified. The account row is
 * locked for the whole step.
 *
 * @return array{status:'applied'|'invalid'|'taken', oldEmail:string, newEmail:string}
 */
function emailConfirmApply(\mysqli $db, string $token, int $userId): array
{
    $invalid = ['status' => 'invalid', 'oldEmail' => '', 'newEmail' => ''];
    if (!emailVerificationTableExists($db)) {
        return $invalid;
    }
    $hash = emailConfirmHash($token);

    return emailDbRetry($db, static function () use ($db, $hash, $userId, $invalid): array {
        $stmt = $db->prepare('SELECT Email FROM tblUsers WHERE Id = ? AND IsActive = 1 FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($user === null) {
            return $invalid;
        }
        $oldEmail = (string)$user[0];

        $now  = gmdate('Y-m-d H:i:s');
        $stmt = $db->prepare(
            'SELECT Email FROM tblEmailVerificationTokens
              WHERE TokenHash = ? AND UserId = ? AND ExpiresAt > ? AND Used = 0 FOR UPDATE'
        );
        $stmt->bind_param('sis', $hash, $userId, $now);
        $stmt->execute();
        $link = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($link === null) {
            return $invalid;
        }
        $newEmail = (string)$link[0];

        if (emailChangeIsNewAddress($oldEmail, $newEmail)) {
            if (emailChangeAddressTaken($db, $newEmail, $userId, true)) {
                return ['status' => 'taken', 'oldEmail' => $oldEmail, 'newEmail' => $newEmail];
            }
            $stmt = $db->prepare(
                'UPDATE tblUsers SET Email = ?, EmailVerified = 1, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?'
            );
            $stmt->bind_param('si', $newEmail, $userId);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $db->prepare('UPDATE tblUsers SET EmailVerified = 1 WHERE Id = ? AND Email = ?');
            $stmt->bind_param('is', $userId, $newEmail);
            $stmt->execute();
            $stmt->close();
        }

        /* Mark this link used first, so the clean-up below leaves it. */
        $stmt = $db->prepare('UPDATE tblEmailVerificationTokens SET Used = 1 WHERE TokenHash = ?');
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $stmt->close();

        if (emailChangeIsNewAddress($oldEmail, $newEmail)) {
            emailChangeDiscardPending($db, $userId, $oldEmail, $newEmail);
        }

        return ['status' => 'applied', 'oldEmail' => $oldEmail, 'newEmail' => $newEmail];
    });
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

/** Base URL for links in mail: the allow-listed host, never the raw Host header. */
function emailLinkBase(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . appCanonicalHost();
}

/**
 * Send a message about an address. Best-effort: never throws.
 *
 * @return bool True when it was accepted for delivery.
 */
function emailChangeSend(string $template, string $to, array $vars): bool
{
    if ($to === '' || !EmailService::isConfigured()) {
        return false;
    }
    try {
        return EmailService::sendTemplate($template, $to, $vars)->ok;
    } catch (\Throwable $e) {
        error_log('[email_change] ' . $template . ' message failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Send the link for `$token` to the address it was issued for. The message
 * names the account and says what confirming does.
 *
 * @param bool $isChange true when confirming moves the account to this address
 */
function emailConfirmSend(string $to, string $username, string $token, bool $isChange): bool
{
    return emailChangeSend('email-verification', $to, [
        'link'         => emailLinkBase() . '/login?verify_token=' . rawurlencode($token),
        'expiresInMin' => 1440,
        'displayName'  => '',
        'accountName'  => $username,
        'isChange'     => $isChange,
        'needsSignIn'  => true,
    ]);
}
