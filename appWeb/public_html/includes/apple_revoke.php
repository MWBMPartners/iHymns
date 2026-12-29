<?php

declare(strict_types=1);

/**
 * iHymns - withdrawing a person's Apple sign-in permission when their account is deleted (#1403, #2300 W10)
 * ============================================================================
 *
 * ELI5
 * ----
 * If somebody signed in with Apple, Apple keeps a note that iHymns may use their Apple ID. When their
 * iHymns account is deleted we ask Apple to remove that note. This file holds that one request. It used to
 * sit inside api.php; it moved here so the daily deletion run can use the very same code.
 *
 * Detailed
 * --------
 *  - Best effort: it never throws, and a failure never stops a deletion (the person's right to delete wins
 *    over a courtesy call to Apple). The outcome word is written to the audit row.
 *  - The caller reads the stored refresh token BEFORE the account is erased, because the row is gone after.
 *
 * @see includes/apple_siwa.php  the Sign in with Apple helpers this uses
 * @link https://developer.apple.com/documentation/sign_in_with_apple/revoke_tokens
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'apple_siwa.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php'; /* getAppSetting() */

/**
 * §3.3A — best-effort Apple `/auth/revoke`. Returns one of the plan's
 * outcome enum values; NEVER throws (every failure is caught and mapped to
 * `failed`) so the caller can safely treat this as a pure side-effect step
 * that cannot abort the deletion.
 *
 * @param array  $linkRow      The tblUserAuthProviders row (Subject, RefreshToken).
 * @param string $reauthMethod Which re-auth rung succeeded — 'siwa' unlocks
 *                               the just-in-time code exchange below when no
 *                               refresh token was already stored.
 * @param array  $body         The request body — read for `authorizationCode`
 *                               ONLY when $reauthMethod === 'siwa'.
 * @return string 'ok'|'failed'|'skipped_no_key'|'skipped_no_token'
 */
function _accountDeleteRevokeApple(array $linkRow, string $reauthMethod, array $body): string
{
    $revokeToken = isset($linkRow['RefreshToken']) && $linkRow['RefreshToken'] !== null
        ? (string)$linkRow['RefreshToken']
        : null;

    $teamId = (string)(getAppSetting('apple_team_id', '') ?? '');
    $keyId  = (string)(getAppSetting('apple_siwa_key_id', '') ?? '');
    $p8Pem  = (string)(getAppSetting('apple_siwa_private_key', '') ?? '');
    $hasKey = ($teamId !== '' && $keyId !== '' && $p8Pem !== '');

    /* No stored refresh token, but THIS request's re-auth was itself a fresh
       SIWA assertion carrying an authorizationCode (§2.6 machinery) — spend
       it now purely to obtain a revocable token before it's gone. */
    if ($revokeToken === null && $reauthMethod === 'siwa' && $hasKey) {
        $authCode = $body['authorizationCode'] ?? null;
        if (is_string($authCode) && $authCode !== '') {
            try {
                $clientSecret = appleSiwaBuildClientSecret($teamId, $keyId, IHYMNS_SIWA_CLIENT_ID, $p8Pem, time());
                if ($clientSecret !== null) {
                    $tokenResp = appleSiwaExchangeCode($authCode, $clientSecret, IHYMNS_SIWA_CLIENT_ID);
                    if ($tokenResp !== null && !empty($tokenResp['refresh_token']) && is_string($tokenResp['refresh_token'])) {
                        $revokeToken = $tokenResp['refresh_token'];
                    }
                }
            } catch (\Throwable $e) {
                /* @lock-check-ignore: revoking an Apple sign-in while an account is deleted. */
                error_log('[api/account_delete token_exchange] ' . $e->getMessage());
            }
        }
    }

    if ($revokeToken === null) {
        return 'skipped_no_token';
    }
    if (!$hasKey) {
        return 'skipped_no_key';
    }

    try {
        $clientSecret = appleSiwaBuildClientSecret($teamId, $keyId, IHYMNS_SIWA_CLIENT_ID, $p8Pem, time());
        if ($clientSecret === null) {
            return 'skipped_no_key'; /* .p8 present but doesn't parse as an EC key — treat as "no usable key". */
        }
        return appleSiwaRevokeToken($revokeToken, 'refresh_token', $clientSecret, IHYMNS_SIWA_CLIENT_ID) ? 'ok' : 'failed';
    } catch (\Throwable $e) {
        /* @lock-check-ignore: revoking an Apple sign-in while an account is deleted. */
        error_log('[api/account_delete revoke] ' . $e->getMessage());
        return 'failed';
    }
}

/**
 * Keep Apple's permission note for a person who asked for deletion in 30 days (#2300 W10).
 *
 * ELI5: when somebody asks for deletion in 30 days we must NOT withdraw Apple's permission yet, or a
 * cancelled deletion would leave Apple sign-in broken. But if the app sent only a one-time code (and we
 * hold no long-lived token for them), that code is spent now and the token it gives is stored the way
 * sign-in stores it, so the daily run can withdraw permission after erasing.
 *
 * Best effort: never throws; a failure is simply "nothing stored".
 *
 * @return string 'stored' | 'already_held' | 'skipped_no_link' | 'skipped_no_key' | 'skipped_no_code' | 'failed'
 */
function appleStoreRefreshTokenFromCode(\mysqli $db, int $userId, string $reauthMethod, array $body): string
{
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_reauth.php';
        if (!_accountDeleteSiwaTablesReady($db)) {
            return 'skipped_no_link';
        }
        $st = $db->prepare("SELECT RefreshToken FROM tblUserAuthProviders WHERE UserId = ? AND Provider = 'apple'");
        $st->bind_param('i', $userId);
        $st->execute();
        $row = $st->get_result()->fetch_row();
        $st->close();
        if ($row === null) {
            return 'skipped_no_link';
        }
        if ($row[0] !== null && (string)$row[0] !== '') {
            return 'already_held';
        }
        $code = $body['authorizationCode'] ?? null;
        if ($reauthMethod !== 'siwa' || !is_string($code) || $code === '') {
            return 'skipped_no_code';
        }
        $teamId = (string)(getAppSetting('apple_team_id', '') ?? '');
        $keyId  = (string)(getAppSetting('apple_siwa_key_id', '') ?? '');
        $p8Pem  = (string)(getAppSetting('apple_siwa_private_key', '') ?? '');
        if ($teamId === '' || $keyId === '' || $p8Pem === '') {
            return 'skipped_no_key';
        }
        $secret = appleSiwaBuildClientSecret($teamId, $keyId, IHYMNS_SIWA_CLIENT_ID, $p8Pem, time());
        if ($secret === null) {
            return 'skipped_no_key';
        }
        $resp = appleSiwaExchangeCode($code, $secret, IHYMNS_SIWA_CLIENT_ID);
        if ($resp === null || empty($resp['refresh_token']) || !is_string($resp['refresh_token'])) {
            return 'failed';
        }
        $token = $resp['refresh_token'];
        $up = $db->prepare("UPDATE tblUserAuthProviders SET RefreshToken = ? WHERE UserId = ? AND Provider = 'apple'");
        $up->bind_param('si', $token, $userId);
        $up->execute();
        $up->close();
        return 'stored';
    } catch (\Throwable $e) {
        error_log('[apple_revoke store] ' . $e->getMessage());
        return 'failed';
    }
}
