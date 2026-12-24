<?php

declare(strict_types=1);

/**
 * iHymns — proving who you are again (the one shared identity check)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE
 * Some actions are important enough that a sign-in alone is not enough: deleting an account, and
 * (accounts plan phase W3, #2300) making a reset link for another person. This file holds the ONE
 * identity check they all use, so it is never copied (rule #22): a password, a fresh Sign in with
 * Apple assertion, or an emailed code; a degenerate account with none of them may type DELETE.
 *
 * Moved here from api.php (#2300, W3) with no change in behaviour. The functions keep their
 * original names because the delete action and its tests already call them.
 *
 * Needs, already loaded by api.php: the database layer, includes/rate_limit.php (loginAttemptsInsert),
 * includes/activity_log.php (logActivity), includes/apple_siwa.php and manage/includes/auth.php
 * (verifyEmailLoginCode).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * Memoized existence probe for the SIWA tables (mirrors the same
 * INFORMATION_SCHEMA pattern as auth_apple's feature gate). account_delete
 * treats absence as "no Apple-specific work to do" rather than an error —
 * deletion must work identically on a docroot where the #1402 migration
 * hasn't been run yet.
 */
function _accountDeleteSiwaTablesReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready === null) {
        $r = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserAuthProviders' LIMIT 1"
        );
        $ready = ($r && $r->fetch_row() !== null);
        if ($r) { $r->close(); }
    }
    return $ready;
}

/** True when $userId has an Apple identity linked. Used by the degenerate-account rung (§3.1). */
function _accountDeleteHasAppleLink(\mysqli $db, int $userId): bool
{
    if (!_accountDeleteSiwaTablesReady($db)) {
        return false;
    }
    $stmt = $db->prepare("SELECT 1 FROM tblUserAuthProviders WHERE UserId = ? AND Provider = 'apple'");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $has = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $has;
}

/**
 * Record a failed account_delete re-auth attempt: a Success=0
 * tblLoginAttempts row (feeds the per-IP rate limit) plus an
 * `account.delete` failure row in tblActivityLog carrying ONLY the fixed
 * `$reason` code and the (already-known, non-PII) numeric user id — never a
 * password, code, or token value. #1929 — Action='account_delete' via the
 * shared primitive (includes/rate_limit.php), so a flood of failed re-auth
 * attempts can no longer inflate the unrelated LOGIN lockout for this IP.
 */
function _accountDeleteRecordFailure(\mysqli $db, string $clientIp, int $userId, string $reason): void
{
    try {
        loginAttemptsInsert($db, $clientIp, 'account_delete', false, 'account_delete');
    } catch (\Throwable $_e) {
        /* Best-effort — a rate-limit bookkeeping failure must never block
           the (already-failing) response from going out. */
    }
    logActivity('account.delete', 'user', (string)$userId, ['reason' => $reason], 'failure');
}

/**
 * §3.1 rung 2 — verify a FRESH SIWA identity-token assertion for re-auth
 * purposes. Runs the FULL RS256 verify (same core as auth_apple) with nonce
 * Purpose `siwa_reauth` (kept separate from `siwa_login` so a sign-in nonce
 * can never be replayed into a delete, or vice versa), then requires the
 * verified `sub` to equal THIS account's own linked Apple Subject — a valid-
 * but-DIFFERENT Apple identity must not authorise deleting someone else's
 * account.
 *
 * @return array{ok:true,method:'siwa'}|array{ok:false,status:int,message:string,recordFailure?:bool,reason?:string}
 */
function _accountDeleteReauthSiwa(\mysqli $db, int $userId, string $identityToken, string $rawNonce): array
{
    if (!_accountDeleteSiwaTablesReady($db)) {
        return ['ok' => false, 'status' => 503, 'message' => 'Sign in with Apple is not yet available.'];
    }

    $stmt = $db->prepare("SELECT Subject FROM tblUserAuthProviders WHERE UserId = ? AND Provider = 'apple'");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $linkRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$linkRow) {
        return ['ok' => false, 'status' => 401, 'message' => 'Invalid Apple identity token.', 'recordFailure' => true, 'reason' => 'no_apple_link'];
    }
    $expectedSub = (string)$linkRow['Subject'];

    $peekParts = appleSiwaDecodeJwtParts($identityToken);
    if ($peekParts === null) {
        return ['ok' => false, 'status' => 401, 'message' => 'Invalid Apple identity token.', 'recordFailure' => true, 'reason' => 'malformed_jwt'];
    }
    $peekKid = $peekParts['header']['kid'] ?? null;
    $peekKid = is_string($peekKid) ? $peekKid : null;

    $jwks = appleSiwaJwksCached($db, $peekKid);
    if ($jwks === null || empty($jwks['keys'])) {
        return ['ok' => false, 'status' => 503, 'message' => 'Sign in with Apple is temporarily unavailable.'];
    }

    $verify = appleSiwaVerifyIdentityToken($identityToken, $jwks, IHYMNS_SIWA_CLIENT_ID, $rawNonce, time());
    if ($verify['ok'] !== true) {
        return ['ok' => false, 'status' => 401, 'message' => 'Invalid Apple identity token.', 'recordFailure' => true, 'reason' => (string)($verify['reason'] ?? 'verify_failed')];
    }

    $claimSub = (string)$verify['claims']['sub'];
    if (!hash_equals($expectedSub, $claimSub)) {
        return ['ok' => false, 'status' => 401, 'message' => 'Invalid Apple identity token.', 'recordFailure' => true, 'reason' => 'sub_mismatch'];
    }

    if (!appleSiwaConsumeNonce($db, 'siwa_reauth', $rawNonce)) {
        return ['ok' => false, 'status' => 401, 'message' => 'Invalid Apple identity token.', 'recordFailure' => true, 'reason' => 'nonce_replay'];
    }

    return ['ok' => true, 'method' => 'siwa'];
}

/**
 * §3.1 rung selector — checks the body for exactly the FIRST applicable
 * re-auth proof, in priority order: password → SIWA assertion → email code →
 * (degenerate-account only) an explicit `confirm: "DELETE"`. Every branch
 * that represents a WRONG proof (not merely an absent one) sets
 * `recordFailure` so the caller feeds the per-IP rate-limit counter.
 *
 * @return array{ok:true,method:string}|array{ok:false,status:int,message:string,recordFailure?:bool,reason?:string}
 */
function _accountDeleteReauth(\mysqli $db, int $userId, array $userDetail, array $body): array
{
    $password = $body['password'] ?? null;
    if (is_string($password) && $password !== '') {
        /* password_verify() against an empty hash (passwordless accounts,
           tblUsers.PasswordHash = '') safely returns false — same behaviour
           case 'auth_login' already relies on — so no separate "does this
           account even have a password" branch is needed. */
        if (!password_verify($password, (string)($userDetail['PasswordHash'] ?? ''))) {
            return ['ok' => false, 'status' => 401, 'message' => 'Current password is incorrect.', 'recordFailure' => true, 'reason' => 'wrong_password'];
        }
        return ['ok' => true, 'method' => 'password'];
    }

    $identityToken = $body['identityToken'] ?? null;
    $nonce = $body['nonce'] ?? null;
    if (is_string($identityToken) && $identityToken !== '' && is_string($nonce) && $nonce !== '') {
        return _accountDeleteReauthSiwa($db, $userId, $identityToken, $nonce);
    }

    $emailCode = $body['email_code'] ?? null;
    if (is_string($emailCode) && $emailCode !== '') {
        $email = (string)($userDetail['Email'] ?? '');
        if ($email === '') {
            return ['ok' => false, 'status' => 400, 'message' => 'Re-authentication required: provide password, identityToken+nonce, or email_code.'];
        }
        /* verifyEmailLoginCode() (manage/includes/auth.php) is single-use +
           10-minute-expiry already — the SAME code minted by the existing
           auth_email_login_request flow to the account's OWN email. */
        $verified = verifyEmailLoginCode($email, $emailCode);
        if ($verified === null) {
            return ['ok' => false, 'status' => 401, 'message' => 'Invalid or expired code.', 'recordFailure' => true, 'reason' => 'wrong_email_code'];
        }
        return ['ok' => true, 'method' => 'email_code'];
    }

    $confirm = $body['confirm'] ?? null;
    if (is_string($confirm) && $confirm === 'DELETE') {
        /* Degenerate account only (no password, no email, no Apple link) —
           there is no credential to prove, so the bearer alone (plus this
           explicit type-to-confirm literal) is accepted. Not reachable via
           any current signup path; documented + accepted per plan §8
           open-decision 3. */
        $degenerate = ((string)($userDetail['PasswordHash'] ?? '') === '')
            && ((string)($userDetail['Email'] ?? '') === '')
            && !_accountDeleteHasAppleLink($db, $userId);
        if ($degenerate) {
            return ['ok' => true, 'method' => 'confirm'];
        }
    }

    return ['ok' => false, 'status' => 400, 'message' => 'Re-authentication required: provide password, identityToken+nonce, or email_code.'];
}
